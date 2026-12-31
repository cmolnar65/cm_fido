<?php
declare(strict_types=1);

/** Per-connection menus and line forms. Never intercept packet, BPQ or forwarding traffic. */
trait CM_FIDO_Terminal_Guide_Session
{
    private ?bool $recordPromptOnly = null;
    private bool $builtInGuide = false;
    private string $guideTheme = 'classic';
    private string $guideLast = 'First call';
    private bool $guideFirstCall = false;
    private array $guideForm = [];
    private array $guideTree = [];

    private function menuBackAvailable(): bool
    {
        return $this->menuEnabled() && $this->menu !== [] && $this->line === ''
            && ($this->areaMenuTitle !== '' || ($this->treeVisible && count($this->treePath) > 1)
                || $this->filesMenu || $this->doorsMenu || $this->mail || $this->fido);
    }

    private function menuBack(): void
    {
        if (!$this->menuBackAvailable()) { return; }
        if ($this->filesMenu || $this->doorsMenu) { $this->dispatch('BACK'); }
        elseif ($this->areaMenuTitle !== '') { $this->dispatch('MENU'); }
        elseif ($this->treeVisible) { $this->selectCustomEntry(0); }
        else { $this->dispatch('NODE'); }
    }

    private function interactiveGuide(): bool
    {
        return !$this->packet && !$this->bpqTerm && in_array($this->displayTransport,['web','telnet','ssh'],true)
            && class_exists('CM_FIDO_Terminal_Guide');
    }

    private function guideWelcome(): void
    {
        $this->applyCallerTheme();
        $last = 0;
        if ($this->userId) {
            $last = (int)get_user_meta($this->userId,'cm_fido_terminal_last',true);
            update_user_meta($this->userId,'cm_fido_terminal_last',time());
        } elseif ($this->packetId) {
            $key = 'cm_fido_terminal_last_packet_'.$this->packetId;
            $last = (int)get_option($key,0);
            update_option($key,time(),false);
        }
        $this->guideFirstCall = !$last;
        if ($last) { $this->guideLast = gmdate('Y-m-d H:i',$last); }
        if (!$this->expert && ($this->userId || $this->packetId)) {
            $this->printLine('Last call (UTC) - '.$this->guideLast);
        }
    }

    private function guideLoginNotices(string $mail,string $tour): void
    {
        $lines=array_values(array_filter([...explode("\n",$mail),$tour]));
        if (!$lines) return;
        if (!$this->screenArtworkActive || ($screen=$this->screenContext())===null) {
            foreach ($lines as $line) $this->printLine($line);
            return;
        }
        $layout=$this->screenSettings($screen)['layout'];
        $afterMenu=$layout['row']+$layout['lines'];
        $rows=array_values(array_filter(range(1,min($this->rows,28)),static fn(int $row): bool =>
            $row!==$layout['prompt_row'] && ($row>$afterMenu || $row<$layout['row'])));
        // Use the space below the menu first and leave the prompt row available.
        $rows=array_slice($rows,-count($lines));
        if (!$rows) return;
        foreach (array_slice($lines,-count($rows)) as $i=>$line) {
            $this->output.=sprintf("\x1b[%d;1H\x1b[2K",$rows[$i]).$this->encodeDisplay($this->displayLabel($line,$this->columns-1));
        }
    }

    private function applyCallerTheme(): void
    {
        $selected = $this->callerPreferences()['theme'] ?? 'default';
        $this->guideTheme = $selected === 'default' ? CM_FIDO_Terminal_Guide::settings()['theme'] : $selected;
        $this->terminalColors = CM_FIDO_Terminal_Colors::normalize((array) ($this->station['terminal_colors'] ?? []));
        if ($this->guideTheme !== 'classic') {
            $this->terminalColors['menu'] = $this->guideTheme === 'green' ? 92 : 93;
        }
    }

    private function navigationTree(): array
    {
        $custom = CM_FIDO_Menu_Trees::saved();
        $this->builtInGuide = false;
        if (!$this->interactiveGuide()) { return $custom; }
        // A tree assigned to other callers must not suppress this caller's guide.
        if ($custom['enabled'] && CM_FIDO_Menu_Trees::root($custom, $this->treeCaller()) !== '') { return $custom; }
        if (!empty(CM_FIDO_Terminal_Screens::saved()['node']['custom']) && $this->hasCustomScreen('node')) { return $custom; }
        $settings = CM_FIDO_Terminal_Guide::settings();
        if (!$settings['enabled']) { return $custom; }
        $this->builtInGuide = true;
        $profile = $settings['staff'][$this->userId] ?? '';
        return $this->guideTree[$profile] ??= CM_FIDO_Terminal_Guide::tree($profile);
    }

    private function guideAsk(string $step, string $prompt): void
    {
        $this->guideForm['step'] = $step;
        $this->guideForm['prompt'] = $prompt;
    }

    private function guideInput(string $line, string $command, string $argument): bool
    {
        if (!$this->guideForm && $command !== 'GUIDE') {
            if ($this->treeRoot() === '') { return false; }
            if ($command === 'SYSOP' && (!$this->builtInGuide || !$this->treeCaller()['sysop'])) { return false; }
            if ($this->filesMenu || $this->doorsMenu) { $this->dispatch($this->filesMenu ? 'NODE' : 'BACK'); }
            if ($this->fido || $this->mail) { $this->dispatch('NODE'); }
            if ($this->fido || $this->mail || $this->closing) { return true; }
            $this->reader = null;
            $this->treePath = $command === 'SYSOP' ? ['home','ops'] : [];
            $this->menuMode = true;
            $this->showCustomMenu(true);
            $this->prompt();
            return true;
        }
        $this->leaveScreenArtwork();
        $this->treeVisible = false;
        $this->menu = $this->displayLines = [];
        $this->reader = null;
        $this->areaMenuTitle = '';
        $this->areaCounts = false;
        $text = trim($line);
        $step = $this->guideForm['step'] ?? '';
        $action = $this->guideForm['action'] ?? strtolower($argument);
        $next = '';
        // A body line is local draft data. Defer mailbox and policy queries until SEND.
        if ($step === 'body' && !in_array(strtoupper($text),['/ABORT','/EX','/SAVE'],true)) {
            if (strlen($this->guideForm['body']) + strlen($line) + 1 > 65536) {
                $this->printLine('Line not added. Message limit reached. Finish with /EX or cancel with /ABORT.');
            } else {
                $this->guideForm['body'] .= $line."\n";
            }
            $this->prompt();
            return true;
        }
        $previous = get_current_user_id();
        try {
            $tour = $action==='tour' || str_starts_with($action,'tour ');
            if ((!$tour && $this->pendingCaller) || (!$this->userId && !$this->packetId)) {
                throw new RuntimeException('Sign in with an approved account.');
            }
            if ($step !== '' && (strtoupper($text) === '/ABORT' || ($step !== 'body' && strtoupper($text) === 'BACK'))) {
                $this->guideForm = [];
                $this->printLine('Closed without sending.');
            } else {
                wp_set_current_user($this->userId);
                $this->guideForm['action'] = $action;
                $next = $this->guideStep($action,$step,$text);
            }
        } catch (RuntimeException $error) {
            $this->printLine($error->getMessage());
            if (strtoupper($text)==='/SAVE' && isset($this->guideForm['operation'])) {
                $this->printLine('The editor is still open. Use /SAVE to try again or /ABORT to close it.');
            } elseif (isset($this->guideForm['operation'])
                && ($step==='draft_edit' || isset($this->guideForm['contact']) || str_starts_with(strtoupper($text),'/USE '))) {
                $this->printLine('The editor is still open. Check the mode and port or use /ABORT to close it.');
            } elseif ($step === 'confirm' && isset($this->guideForm['body'])) {
                $this->printLine('Draft retained. Use /ABORT to discard or correct the destination.');
                $this->guideAsk('retry','Destination or /ABORT');
            } else {
                $this->guideForm = [];
            }
        } finally {
            wp_set_current_user($previous);
        }
        if ($next !== '') {
            $this->guideForm = [];
            if ($action === 'file') {
                $this->dispatch('FILES');
                if (!$this->filesMenu) { return true; }
            }
            $this->dispatch($next);
        } else {
            $this->prompt();
        }
        return true;
    }

    private function guideStep(string $action, string $step, string $text): string
    {
        $form = &$this->guideForm;
        if (in_array($action,['health','publish','review','outreview','user','flags'],true)) {
            if ($this->userId) { wp_cache_delete($this->userId,'user_meta'); }
            $profile = CM_FIDO_Terminal_Guide::settings()['staff'][$this->userId] ?? '';
            if (!CM_FIDO_Packet_Terminal_Data::isSysop($this->userId)
                && !($this->userId && user_can($this->userId,'read') && CM_FIDO_Terminal_Guide::grants($profile,$action))) {
                throw new RuntimeException('Access denied.');
            }
        }
        if ($action==='tour' || str_starts_with($action,'tour ')) {
            $form=[];
            $this->printMailResult('TOUR',CM_FIDO_First_Login::terminal(
                $this->userId,$this->packetId,substr($action,5),$this->pendingCaller));
            return '';
        }
        $info = [
            'help'=>"File Areas | Messaging | Doors | Chat | Utilities\nMessaging > Combined Inbox for private mail. Echomail Areas and Packet Bulletins are under Messaging.\nSelect a number or use arrows and Enter. BACK goes up, MAIN returns home.\nBBS enters packet mail. NODE returns from mail. B or BYE logs off at the node.\nHELP MENU lists actions. MENU OFF hides menus. MENU restores them.\nUse /ABORT in a form. MAIL HELP lists direct commands.\nHELP menus shows the layout. HELP TOPICS lists the manual. HELP SEARCH words finds commands. HELP mailbox covers guided mail.",
            'profile'=>'SETTINGS PROFILE NAME|QTH|ZIP|HOMEBBS [new value]. Use SETTINGS HELP for current preferences.',
            'radio'=>"PORTS lists available ports. CONNECT port callsign opens a link.\nMON port watches traffic. MON OFF stops it. /DISCONNECT leaves a remote link.\n".CM_FIDO_Mail_Policy::WARNING,
            'areas'=>"Messaging > Echomail Areas > network or All areas. Messaging > Packet Bulletins for packet areas.\nBBS or FIDO, then AREAS and AREA tag. In FIDO use SUBSCRIBE or UNSUBSCRIBE in the selected area.\nL lists messages. R number reads. U switches unread in the graphical list.\nFIND text searches loaded headers. NEWMAIL scans your areas. NODE returns.",
            'news'=>$action==='news' ? (CM_FIDO_Terminal_Guide::news() ?: 'No station news posted.') : '',
        ];
        if (isset($info[$action])) {
            $form = [];
            $this->printMailResult('MAIL',$info[$action]);
            return '';
        }
        if ($action === 'health') {
            wp_cache_delete('cm_fido_packet_forwarding_status','options');
            $snapshot = get_option('cm_fido_packet_forwarding_status',[]);
            $health = $snapshot['axip'] ?? [];
            $age = time() - (int)($snapshot['published_at'] ?? 0);
            $this->printLine(!$health || $age>45 ? 'No recent AX/IP heartbeat.' :
                sprintf('AX/IP snapshot %ds ago. Inbound files %s. Pending claims %s.', $age,
                    $health['spool']['files'] ?? '?',$health['pending']['claim'] ?? '?'));
            $form = [];
            return '';
        }
        if ($action === 'publish') {
            if (!$step) {
                $this->printLine(CM_FIDO_Terminal_Guide::news() ?: 'No station news posted.');
                $this->guideAsk('news','Replacement announcement or /ABORT');
            } elseif ($step === 'news' && $text !== '') {
                $form['news'] = sanitize_text_field($text);
                $this->guideAsk('approve','Type PUBLISH to replace current news');
            } else {
                if ($step === 'approve' && $text === 'PUBLISH') {
                    update_option(CM_FIDO_Terminal_Guide::NEWS,$form['news'],false);
                    CM_FIDO_Mail_Policy::audit('station-news',$this->userId,'',true);
                    $this->printLine('Station news saved.');
                } else { $this->printLine('Unchanged.'); }
                $form = [];
            }
            return '';
        }
        if ($action === 'wp') {
            if (!$step) {
                $this->guideAsk('input','White Pages name or callsign');
                return '';
            }
            if (!preg_match('/^[^\p{C}]{1,128}$/uD',$text)) throw new RuntimeException('Enter a name or callsign.');
            $this->guideForm = [];
            $this->dispatch('BBS');
            return $this->mail && !$this->closing && $this->loginStage === '' ? 'WP '.$text : '';
        }
        if (in_array($action,['file','js8','user','flags'],true)) {
            if (!$step) {
                if ($action === 'js8') {
                    $ports = array_keys(CM_FIDO_JS8_Received::receivePorts());
                    if (!$ports) { throw new RuntimeException('No enabled JS8 ports.'); }
                    $this->printLine('Enabled JS8 ports - '.implode(', ',$ports));
                }
                $this->guideAsk('input',match($action) {
                    'file'=>'File search words','js8'=>'JS8 port',
                    'flags'=>'Call and flags, e.g. K1ABC +EXPERT, or /ABORT',default=>'Packet callsign or /ABORT',
                });
            } elseif ($action === 'file' && $text !== '') {
                return 'SEARCH '.$text;
            } elseif ($action === 'js8' && preg_match('/^[1-9][0-9]{0,4}$/D',$text)) {
                return 'JS8 CONSOLE '.$text;
            } elseif ($action === 'user' && preg_match('/^[A-Z0-9\/-]{1,16}$/iD',$text)) {
                $this->printLine((string)CM_FIDO_Packet_Terminal_Data::sysop($this->userId,'EU',$text));
                $form = [];
            } elseif ($action === 'flags' && $step === 'input' && preg_match('/^[A-Z0-9\/-]{1,16}( [+-][A-Z]+)+$/iD',$text)) {
                $form['edit'] = strtoupper($text);
                $this->guideAsk('confirm','Apply '.$form['edit'].'? Type APPLY');
            } elseif ($action === 'flags' && $step === 'confirm' && $text === 'APPLY') {
                $this->printLine((string)CM_FIDO_Packet_Terminal_Data::sysop($this->userId,'EU',$form['edit']));
                CM_FIDO_Mail_Policy::audit('terminal-flags',$this->userId,$form['edit'],true);
                $form = [];
            } else { throw new RuntimeException('Invalid input or cancelled.'); }
            return '';
        }
        if ($action==='book' || $action==='drafts') {
            $this->guideWorkspace($action,$step,$text);
            return '';
        }
        $this->guideMail($action,$step,$text);
        return '';
    }

    private function guideMail(string $action, string $step, string $text): void
    {
        $form = &$this->guideForm;
        if (str_starts_with($action,'in ')) {
            $form['filter'] = CM_FIDO_Mail_Workspace::mode(substr($action,3));
            $action = 'in';
        }
        $review = in_array($action,['review','outreview'],true);
        $sent = in_array($action,['sent','outreview','findout','outtrash'],true);
        $trash = in_array($action,['trash','outtrash'],true);
        if (!$step) {
            $form += ['page'=>1,'search'=>'','owner'=>$this->userId,'packet'=>$this->packetId,'guest'=>''];
            if ($review) {
                $this->guideAsk('owner','Read-only review - WP ID, packet:ID or guest:CALL');
                return;
            }
            if (in_array($action,['search','findout'],true)) {
                $this->guideAsk('search','Search words');
                return;
            }
            if ($action === 'write') {
                $form['operation'] = 'compose';
                $form['key']='';
                $step = 'start';
            } elseif (!in_array($action,['in','sent','trash','outtrash'],true)) {
                throw new RuntimeException('Use GUIDE HELP.');
            }
        }
        if ($step === 'owner') {
            if (!preg_match('/^(?:([1-9][0-9]*)|packet:([1-9][0-9]*)|guest:([A-Z0-9\/-]{1,16}))$/iD',$text,$m)) {
                throw new RuntimeException('Invalid mailbox.');
            }
            $form['owner'] = (int)$m[1];
            $form['packet'] = (int)($m[2] ?? 0);
            $form['guest'] = strtoupper($m[3] ?? '');
        }
        $box = new CM_FIDO_Mailbox($form['owner'],$form['packet'],$review?$this->userId:0,$form['guest']);
        if ($review && $step === 'owner') {
            CM_FIDO_Mail_Policy::audit('review-list',$form['owner'],$text,true);
        }
        if ($step === 'search') { $form['search'] = $text; }
        $key = strtoupper($text);
        if ($step === 'list' || $step === 'read') {
            if ($step === 'read' && !$review && !$trash && in_array($key,['R','F'],true)) {
                $form['operation'] = $key === 'R' ? 'reply' : 'forward';
                $step = 'start';
            } elseif ($step==='read' && !$review && !$trash && $key==='SAVE ADDRESS') {
                $row=$box->open($form['key']);
                $to=CM_FIDO_Mailbox::destination($row);
                $saved=(new CM_FIDO_Mail_Workspace($box))->saveContact('',0,substr($to,0,64),
                    $row['mode'],CM_FIDO_Mail_Workspace::radioMode($row['mode'])?(int)$row['port']:0,$to);
                $this->printLine('Contact saved as '.$saved['id'].'. Use GUIDE BOOK to edit it.');
                return;
            } elseif ($step === 'read' && !$review && $key === ($trash?'RESTORE':'TRASH')) {
                $box->trash($form['key'],$trash);
                $this->printLine('Mailbox updated.');
            } elseif ($step === 'list' && ctype_digit($text) && isset($form['keys'][(int)$text-1])) {
                $form['index'] = (int)$text-1;
                $step = 'open';
            } elseif ($step === 'read' && in_array($key,['N','P'],true) && isset($form['keys'][$form['index']+($key==='N'?1:-1)])) {
                $form['index'] += $key==='N'?1:-1;
                $step = 'open';
            } elseif ($step === 'list' && $key==='N' && $form['more']) {
                ++$form['page'];
            } elseif ($step === 'list' && $key==='P' && $form['page']>1) {
                --$form['page'];
            } elseif ($step === 'list' && $key==='') {
                $form = [];
                return;
            }
        }
        if ($step === 'open') {
            $form['key'] = $form['keys'][$form['index']];
            $row = $box->open($form['key'],true,$trash);
            $this->guideAsk('read','N/P list neighbors, Enter list'.($review?' (review only)':($trash?', RESTORE':($sent?', F forward':', R reply, F forward').', SAVE ADDRESS, TRASH')));
            $this->printMailResult('MAIL', [
                'heading' => CM_FIDO_Mailbox_UI::indicatorLine($box)."\n".CM_FIDO_Mailbox_UI::summary($row)
                    .(!empty($row['scan'])?' Attachment scan: '.$row['scan']:''),
                'body' => $row['body'], 'ansi_source' => $row['ansi_source'] ?? null,
                'unverified' => !empty($row['is_unverified']),
            ]);
            return;
        }
        if (!$review && !$trash && in_array($step,['start','port','mode','to','subject','body','confirm','retry','draft_edit'],true)) {
            $this->guideWrite($box,$step,$text);
            return;
        }
        $rows = $box->listing($sent,$form['page'],$form['filter'] ?? '',$form['search'],false,$trash);
        $form['more'] = count($rows)>CM_FIDO_Mailbox::PAGE;
        $rows = array_slice($rows,0,CM_FIDO_Mailbox::PAGE);
        $form['keys'] = array_column($rows,'key');
        $lines = [($review?'Read-only review / ':'').($trash?'Deleted / ':'').($sent?'Sent':'Inbox').' - page '.$form['page'],
            CM_FIDO_Mailbox_UI::indicatorLine($box)];
        foreach ($rows as $i=>$row) { $lines[] = ($i+1).'  '.CM_FIDO_Mailbox_UI::summary($row); }
        if (!$rows) { $lines[] = 'No matching messages.'; }
        $this->guideAsk('list','Number to read'.($form['more']?', N next':'').($form['page']>1?', P previous':'').', Enter to return');
        $this->printMailResult('MAIL',implode("\n",$lines));
    }

    private function guideWorkspace(string $action,string $step,string $text): void
    {
        $form = &$this->guideForm;
        $box = new CM_FIDO_Mailbox($this->userId,$this->packetId);
        $workspace = new CM_FIDO_Mail_Workspace($box);
        if ($step!=='' && $text==='') {
            $form=[];
            return;
        }
        if ($action==='book') {
            if ($step!=='') {
                [$verb,$arguments]=array_pad(explode(' ',$text,2),2,'');
                $verb=strtoupper($verb);
                if ($verb==='ADD' || $verb==='EDIT') {
                    $parts=array_map('trim',explode('|',$arguments,$verb==='ADD'?4:5));
                    $id=$verb==='EDIT'?strtolower((string)array_shift($parts)):'';
                    if (count($parts)!==4 || ($parts[2]!=='' && !ctype_digit($parts[2]))) {
                        throw new RuntimeException('Use ADD name|mode|port|destination or EDIT ID|name|mode|port|destination.');
                    }
                    [$label,$mode,$port,$to]=$parts;
                    $saved=$workspace->saveContact($id,(int)($form['revisions'][$id] ?? 0),$label,$mode,(int)$port,$to);
                    $this->printLine('Contact saved as '.$saved['id'].'.');
                } elseif ($verb==='DELETE') {
                    $id=strtolower($arguments);
                    $workspace->delete('contacts',$id,(int)($form['revisions'][$id] ?? 0));
                    $this->printLine('Contact deleted.');
                } elseif ($verb==='WRITE') {
                    $contact=$workspace->contact(strtolower($arguments));
                    $writer=['action'=>'write','owner'=>$this->userId,'packet'=>$this->packetId,'guest'=>'',
                        'operation'=>'compose','key'=>''];
                    if (!$contact['port'] && CM_FIDO_Mail_Workspace::radioMode($contact['mode'])) {
                        $form=$writer+['contact'=>$contact];
                        $this->guideAsk('port','Port for '.self::cleanOutput($contact['mode'].' '.$contact['to']));
                    } else {
                        $form=$this->guideContact($box,$writer,$contact);
                        $this->guideAsk('subject','Subject');
                    }
                    return;
                } else {
                    $this->printLine('Use ADD, EDIT, DELETE or WRITE.');
                }
            }
            $contacts=$workspace->contacts();
            $form['revisions']=[];
            foreach ($contacts as $id=>$row) {
                $form['revisions'][$id]=$row['revision'];
                $this->printLine(self::cleanOutput($id.' '.$row['label'].' · '.$row['mode'].' · '.$row['port'].' · '.$row['to']));
            }
            if (!$contacts) $this->printLine('No saved contacts.');
            $this->printLine('ADD name|mode|port|destination · EDIT ID|name|mode|port|destination');
            $this->guideAsk('workspace','WRITE ID, DELETE ID, ADD or EDIT. Enter to close');
            return;
        }
        if ($step!=='') {
            if (str_starts_with(strtoupper($text),'DELETE ')) {
                $id=strtolower(trim(substr($text,7)));
                $workspace->delete('drafts',$id,(int)($form['revisions'][$id] ?? 0));
                $this->printLine('Draft deleted.');
            } else {
                $draft=$workspace->draft(strtolower($text));
                $form=$draft+['action'=>'write','owner'=>$this->userId,'packet'=>$this->packetId,'guest'=>''];
                $this->guideDraftInfo();
                return;
            }
        }
        $drafts=$workspace->drafts();
        $form['revisions']=[];
        foreach ($drafts as $draft) {
            $form['revisions'][$draft['id']]=$draft['revision'];
            $this->printLine(self::cleanOutput($draft['id'].' '.(!empty($draft['uncertain'])?'Check Sent Mail before deleting this draft':
                (!empty($draft['restricted'])?'Unavailable under current mailbox permissions':
                ucfirst($draft['operation']).' '.$draft['mode'].' '.$draft['subject']))));
        }
        if (!$drafts) $this->printLine('No saved drafts.');
        $this->guideAsk('workspace','Draft ID to resume, DELETE ID, or Enter to close');
    }

    private function guideContact(CM_FIDO_Mailbox $box,array $form,array $contact): array
    {
        $candidate=array_replace($form,array_intersect_key($contact,array_flip(['mode','port','to'])));
        if (!$candidate['port'] && CM_FIDO_Mail_Workspace::radioMode($candidate['mode'])) {
            $candidate['port']=(int)($form['port'] ?? 0);
        }
        $box->checkEditor(CM_FIDO_Mail_Workspace::editorFields($candidate));
        return $candidate;
    }

    private function guideDraftInfo(): void
    {
        $form=$this->guideForm;
        $this->printLine(self::cleanOutput(ucfirst($form['operation']).' · '.$form['mode'].' · Port '.$form['port'].' · '.$form['to']));
        if ($form['subject']!=='') $this->printLine(self::cleanOutput('Subject: '.$form['subject']));
        $this->printLine('PORT n · MODE name · TO address · SUBJECT text · BODY (replace) · APPEND');
        $this->printLine('SHOW displays the body. /BOOK lists addresses. /USE ID selects a contact. /SAVE saves. /EX reviews.');
        $this->guideAsk('draft_edit','Draft editor');
    }

    private function guideDraftEdit(CM_FIDO_Mailbox $box,string $text): void
    {
        $form = &$this->guideForm;
        [$verb,$value]=array_pad(explode(' ',$text,2),2,'');
        switch (strtoupper($verb)) {
            case 'PORT':
                if (!ctype_digit($value) || (int)$value>255) throw new RuntimeException('Enter a port from 0 to 255.');
                $form['port']=(int)$value;
                $this->printLine(implode(' / ',$box->editorModes($form['operation'],$form['key'],$form['port'])));
                break;
            case 'MODE':
                $mode=CM_FIDO_Mail_Workspace::mode($value);
                if (!in_array($mode,$box->editorModes($form['operation'],$form['key'],$form['port']),true)) {
                    $this->printLine('Select a permitted mode for the port.');
                } else {
                    $form['mode']=$mode;
                }
                break;
            case 'TO':
                if (strlen($value)>256 || !CM_FIDO_Plain_Text::valid($value,false)) {
                    $this->printLine('Check destination length and characters.');
                    break;
                }
                $form['to']=$value;
                break;
            case 'SUBJECT':
                if ($form['operation']==='compose' && strlen($value)<=128) $form['subject']=$value;
                break;
            case 'BODY':
            case 'APPEND':
                if (strtoupper($verb)==='BODY') $form['body']='';
                elseif ($form['body']!=='' && !str_ends_with($form['body'],"\n") && strlen($form['body'])<65536) {
                    $form['body'].="\n";
                }
                $this->guideAsk('body','Text, /EX to review, /SAVE to save, /ABORT to close');
                break;
            case 'SHOW':
                $this->printLine($form['body']);
                break;
            case '/EX':
                $this->guideConfirm();
                break;
            default:
                $this->guideDraftInfo();
        }
    }

    private function guideConfirm(): void
    {
        $form=$this->guideForm;
        $port=!empty($form['port'])?' port '.$form['port']:'';
        $this->guideAsk('confirm',self::cleanOutput($form['operation'].' via '.($form['mode'] ?? '').$port
            .' to '.($form['to'] ?? '')).' - type SEND or /SAVE');
    }

    private function guideWrite(CM_FIDO_Mailbox $box, string $step, string $text): void
    {
        $form = &$this->guideForm;
        $op = $form['operation'];
        if (strtoupper($text)==='/SAVE') {
            $saved=(new CM_FIDO_Mail_Workspace($box))->saveDraft($form['id'] ?? '',$form['revision'] ?? 0,$form);
            $this->printLine('Draft saved as '.$saved['id'].'. Open it with GUIDE DRAFTS.');
            $form=[];
            return;
        }
        if (in_array($step,['port','mode','to','draft_edit','retry'],true) && strtoupper($text)==='/BOOK') {
            $contacts=(new CM_FIDO_Mail_Workspace($box))->contacts();
            foreach ($contacts as $id=>$row) $this->printLine(self::cleanOutput($id.' '.$row['label'].' · '.$row['mode'].' · '.$row['to']));
            if (!$contacts) $this->printLine('No contacts. Use GUIDE BOOK to add them.');
            else $this->printLine('Use /USE ID to select a contact.');
            return;
        }
        if (in_array($step,['port','mode','to','draft_edit','retry'],true) && str_starts_with(strtoupper($text),'/USE ')) {
            $workspace=new CM_FIDO_Mail_Workspace($box);
            $form=$this->guideContact($box,$form,$workspace->contact(strtolower(trim(substr($text,5)))));
            unset($form['contact']);
            if ($step==='draft_edit') $this->guideDraftInfo();
            elseif ($step==='retry') $this->guideConfirm();
            else {
                $form['body'] ??= '';
                $this->guideAsk($op==='compose'?'subject':'body',$op==='compose'?'Subject':'Text, /EX to finish or /SAVE');
            }
            return;
        }
        switch ($step) {
            case 'draft_edit':
                $this->guideDraftEdit($box,$text);
                break;
            case 'start':
                $this->printLine(CM_FIDO_Mail_Policy::WARNING);
                $this->printLine('Use /SAVE to save or /ABORT to close. /BOOK lists contacts. Radio modes use numbered ports.');
                $this->guideAsk('port','Port number or Enter for original / non-radio');
                break;
            case 'port':
                if ($text!=='' && (!ctype_digit($text) || (int)$text>255)) { throw new RuntimeException('Invalid port.'); }
                $form['port'] = (int)$text;
                if (isset($form['contact'])) {
                    $form=$this->guideContact($box,$form,$form['contact']);
                    unset($form['contact']);
                    $this->guideAsk('subject','Subject');
                    break;
                }
                $row = $op==='compose' ? null : $box->open($form['key']);
                $form['origin'] = $row['mode'] ?? '';
                $form['modes'] = $row ? $box->modes($row,$op,$form['port'] ?: (int)$row['port']) : $box->composeModes($form['port']);
                if (!$form['modes']) { throw new RuntimeException('No permitted modes for this port.'); }
                $this->guideAsk('mode',implode('/',$form['modes']).($row?' ['.$row['mode'].']':''));
                break;
            case 'mode':
                $mode = $text ?: $form['origin'];
                $form['mode'] = array_combine(array_map('strtolower',$form['modes']),$form['modes'])[strtolower($mode)] ?? '';
                if (!$form['mode']) { $this->printLine('Select a listed mode.'); return; }
                $default = $op==='reply' && $form['origin']===$form['mode'] ? CM_FIDO_Mailbox::destination($box->open($form['key'])) : '';
                $form['default'] = $default;
                $this->guideAsk('to','Destination'.($default!==''?' ['.self::cleanOutput($default).']':''));
                break;
            case 'to':
                $form['to'] = $text ?: $form['default'];
                if ($form['to']==='') { return; }
                if ($op==='compose') { $this->guideAsk('subject','Subject'); break; }
                // Continue to the body with the original subject.
            case 'subject':
                if ($step==='subject') {
                    if ($text==='' || strlen($text)>128) { $this->printLine('Use 1 to 128 bytes.'); return; }
                    $form['subject'] = $text;
                }
                $form['body'] = '';
                $this->guideAsk('body','Text, /EX to finish or /ABORT');
                break;
            case 'body':
            case 'retry':
                if ($step === 'retry') {
                    if ($text === '') { break; }
                    $form['to'] = $text;
                }
                $this->guideConfirm();
                break;
            case 'confirm':
                if ($text !== 'SEND') { $this->printLine('Cancelled.'); }
                else {
                    $this->printLine((new CM_FIDO_Mail_Workspace($box))->send($form['id'] ?? '',
                        $form['revision'] ?? 0,$form));
                }
                $form = [];
        }
    }
}
