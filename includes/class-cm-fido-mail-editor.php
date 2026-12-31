<?php
declare(strict_types=1);
defined('ABSPATH') || exit;

/** Web entry points for the same personal mail workspace used by the terminal. */
final class CM_FIDO_Mail_Editor
{
    private static function query(string $name): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The editor GET parameters select a draft, contact or source to display.
        return is_string($_GET[$name] ?? null)?sanitize_text_field(wp_unslash($_GET[$name])):'';
    }

    private static function field(string $name): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only called after the editor nonce check. Field-specific validation preserves literal subject and body text.
        return is_string($_POST[$name] ?? null)?wp_unslash($_POST[$name]):'';
    }

    private static function link(string $label,array $args): void
    {
        echo '<a class="cm-fido-mail-button" href="'.esc_url(CM_FIDO_Mailbox_UI::url($args)).'">'.esc_html($label).'</a> ';
    }

    public static function navigation(): void
    {
        self::link('Compose',['mailbox'=>'compose']);
        self::link('Drafts',['mailbox'=>'drafts']);
        self::link('Address book',['mailbox'=>'address-book']);
    }

    private static function number(string $value,int $max): int
    {
        if ($value==='') return 0;
        if (!ctype_digit($value) || (int)$value>$max) throw new RuntimeException('Invalid number.');
        return (int)$value;
    }

    public static function web(string $page,int $user): void
    {
        try {
            $box = new CM_FIDO_Mailbox($user);
            $box->workspaceOwner();
        } catch (RuntimeException $error) {
            wp_die(esc_html($error->getMessage()),'', ['response'=>403]);
        }
        $workspace = new CM_FIDO_Mail_Workspace($box);
        $notice = '';
        $draft = null;
        $contact = [];
        $title = ['compose'=>'Compose personal mail','drafts'=>'Saved drafts','address-book'=>'Address book'][$page];
        try {
            if (isset($_SERVER['REQUEST_METHOD']) && sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD']))==='POST') {
                check_admin_referer('cm_fido_mail_editor');
                $action = self::field('editor_action');
                $id = self::field('entry');
                $revision = self::number(self::field('revision'),PHP_INT_MAX);
                if ($page==='drafts' && $action==='delete') {
                    $workspace->delete('drafts',$id,$revision);
                    $notice='Draft deleted.';
                } elseif ($page==='address-book' && in_array($action,['save','delete'],true)) {
                    if ($action==='delete') {
                        $workspace->delete('contacts',$id,$revision);
                        $notice='Contact deleted.';
                    } else {
                        $contact = ['id'=>$id,'revision'=>$revision,'label'=>self::field('label'),'mode'=>self::field('mode'),
                            'port'=>self::number(self::field('port'),255),'to'=>self::field('to')];
                        $workspace->saveContact($id,$revision,$contact['label'],$contact['mode'],$contact['port'],$contact['to']);
                        $notice='Contact saved.';
                    }
                    $contact=[];
                } elseif ($page==='compose' && in_array($action,['refresh','contact','save','send'],true)) {
                    $draft = CM_FIDO_Mail_Workspace::editorFields([
                        'operation'=>self::field('operation'),'key'=>self::field('source'),'mode'=>self::field('mode'),
                        'port'=>self::number(self::field('port'),255),'to'=>self::field('to'),
                        'subject'=>self::field('subject'),'body'=>self::field('body'),
                    ]) + ['id'=>$id,'revision'=>$revision];
                    if ($id!=='') {
                        try { $workspace->draft($id); }
                        catch (RuntimeException $error) { $draft=null; throw $error; }
                    }
                    if ($action==='contact') {
                        $pick = $workspace->contact(self::field('contact'));
                        $candidate = array_replace($draft,array_intersect_key($pick,array_flip(['mode','port','to'])));
                        if (!$candidate['port'] && CM_FIDO_Mail_Workspace::radioMode($candidate['mode'])) {
                            $candidate['port']=$draft['port'];
                        }
                        $box->checkEditor($candidate);
                        $draft=$candidate;
                        $notice='Contact selected.';
                    } elseif ($action==='save') {
                        $saved=$workspace->saveDraft($id,$revision,$draft);
                        wp_safe_redirect(CM_FIDO_Mailbox_UI::url(['mailbox'=>'compose','draft'=>$saved['id'],'draft_saved'=>'1']),303);
                        exit;
                    } elseif ($action==='send') {
                        $notice=$workspace->send($id,$revision,$draft);
                        $token=wp_generate_password(24,false);
                        set_transient('cm_mail_'.$user.'_'.$token,$notice,120);
                        wp_safe_redirect(CM_FIDO_Mailbox_UI::url(['mailbox'=>'sent','result'=>$token]),303);
                        exit;
                    }
                }
            } elseif ($page==='compose') {
                $id=self::query('draft');
                if ($id!=='') {
                    $draft=$workspace->draft($id);
                    if (self::query('draft_saved')==='1') $notice='Draft saved.';
                } else {
                    $draft=self::newMessage($box,self::query('operation'),self::query('source'));
                }
            } elseif ($page==='address-book') {
                $id=self::query('entry');
                if ($id!=='') $contact=['id'=>$id]+$workspace->contact($id);
                elseif (($source=self::query('source'))!=='') {
                    $row=$box->open($source);
                    $contact=['to'=>CM_FIDO_Mailbox::destination($row),'mode'=>$row['mode'],
                        'port'=>CM_FIDO_Mail_Workspace::radioMode($row['mode'])?(int)$row['port']:0];
                }
            }
        } catch (RuntimeException $error) {
            $notice=$error->getMessage();
        }

        CM_FIDO_Page_Layout::header();
        echo '<main class="cm-fido-netmail">'.wp_kses_post(CM_FIDO_Menu_Standard::back($page==='compose' ? 'messaging' : 'tools')).'<h1>'.esc_html($title).'</h1><nav aria-label="Personal mail">';
        self::link('Inbox',['mailbox'=>'in']);
        self::navigation();
        echo '</nav>';
        if ($notice!=='') echo '<p role="status">'.esc_html($notice).'</p>';
        try {
            if ($page==='address-book') self::renderBook($workspace,$contact);
            elseif ($page==='drafts') self::renderDrafts($workspace);
            elseif ($draft!==null) self::renderComposer($box,$workspace,$draft);
        } catch (RuntimeException $error) {
            echo '<p role="status">'.esc_html($error->getMessage()).'</p>';
        }
        echo '</main>';
        CM_FIDO_Page_Layout::footer();
        exit;
    }

    private static function newMessage(CM_FIDO_Mailbox $box,string $operation,string $source): array
    {
        if ($source==='') return CM_FIDO_Mail_Workspace::editorFields([]);
        if (!in_array($operation,['reply','forward'],true)) throw new RuntimeException('Choose Reply or Forward from the original message.');
        $row=$box->open($source);
        $modes=$box->editorModes($operation,$source,(int)$row['port']);
        return CM_FIDO_Mail_Workspace::editorFields([
            'operation'=>$operation,'key'=>$source,'port'=>(int)$row['port'],
            'mode'=>in_array($row['mode'],$modes,true)?$row['mode']:'',
            'to'=>$operation==='reply'?CM_FIDO_Mailbox::destination($row):'',
        ]);
    }

    private static function form(string $page,string $id='',int $revision=0): void
    {
        echo '<form method="post" action="'.esc_url(CM_FIDO_Mailbox_UI::url(['mailbox'=>$page])).'">';
        wp_nonce_field('cm_fido_mail_editor');
        echo '<input type="hidden" name="entry" value="'.esc_attr($id).'">'
            .'<input type="hidden" name="revision" value="'.esc_attr((string)$revision).'">';
    }

    private static function renderBook(CM_FIDO_Mail_Workspace $workspace,array $contact): void
    {
        echo '<p>Use saved destinations in Compose, Reply or Forward. Port 0 uses the editor’s port.</p>';
        self::form('address-book',$contact['id'] ?? '',$contact['revision'] ?? 0);
        echo '<p><label>Contact name <input name="label" maxlength="64" value="'.esc_attr($contact['label'] ?? '').'"></label></p>';
        self::chooseMode(CM_FIDO_Mail_Policy::MODES,$contact['mode'] ?? '');
        self::addressFields((int)($contact['port'] ?? 0),$contact['to'] ?? '');
        echo '<p><button name="editor_action" value="save">Save contact</button></p></form>';
        if (isset($contact['id'])) self::link('New contact',['mailbox'=>'address-book']);
        foreach ($workspace->contacts() as $id=>$row) {
            echo '<section><p>'.esc_html($row['label'].' · '.$row['mode'].' · '.$row['to']
                .($row['port']?' · Port '.$row['port']:'')).' ';
            self::link('Edit',['mailbox'=>'address-book','entry'=>$id]);
            echo '</p>';
            self::form('address-book',(string)$id,$row['revision']);
            echo '<button name="editor_action" value="delete">Delete contact</button></form></section>';
        }
    }

    private static function renderDrafts(CM_FIDO_Mail_Workspace $workspace): void
    {
        $rows=$workspace->drafts();
        if (!$rows) {
            echo '<p>No saved drafts.</p>';
            return;
        }
        $columns = ['Mode', 'Operation', 'Subject', 'Updated (UTC)', 'Actions'];
        CM_FIDO_Page_Layout::open_list('Saved drafts', 'mail-drafts', $columns);
        foreach ($rows as $draft) {
            CM_FIDO_Page_Layout::list_row($columns, [
                $draft['mode'] ?? '—', ucfirst($draft['operation'] ?? '—'),
                static function () use ($draft): void {
                    if (!empty($draft['uncertain'])) {
                        echo 'Send outcome uncertain. Check Sent Mail before deleting this draft.';
                    } elseif (!empty($draft['restricted'])) {
                        echo 'Draft unavailable under current mailbox permissions.';
                    } else {
                        $subject = $draft['subject'] ?: ucfirst($draft['operation']).' draft';
                        $url = CM_FIDO_Mailbox_UI::url(['mailbox'=>'compose','draft'=>$draft['id']]);
                        echo '<a href="' . esc_url($url) . '">' . esc_html($subject) . '</a>';
                    }
                },
                gmdate('Y-m-d H:i', $draft['updated']),
                static function () use ($draft): void {
                    self::form('drafts', $draft['id'], $draft['revision']);
                    echo '<button class="cm-fido-mail-button" name="editor_action" value="delete">Delete draft</button></form>';
                },
            ]);
        }
        CM_FIDO_Page_Layout::close_list();
    }

    private static function chooseMode(array $modes,string $selected): void
    {
        echo '<p><label>Delivery mode <select name="mode"><option value="">Select a mode</option>';
        foreach ($modes as $mode) echo '<option value="'.esc_attr($mode).'"'.selected($selected,$mode,false).'>'.esc_html($mode).'</option>';
        echo '</select></label></p>';
    }

    private static function addressFields(int $port,string $to): void
    {
        echo '<p><label>Port <input type="number" name="port" min="0" max="255" value="'.esc_attr((string)$port).'"></label> '
            .'<label>Destination <input name="to" maxlength="256" value="'.esc_attr($to).'"></label></p>';
        echo '<p>Packet CALL@BBS · FTN Name@zone:net/node · QWKnet peer/name · Local SYSOP</p>';
    }

    private static function renderComposer(CM_FIDO_Mailbox $box,CM_FIDO_Mail_Workspace $workspace,array $draft): void
    {
        $modes=$box->editorModes($draft['operation'],$draft['key'],$draft['port']);
        if ($draft['key']!=='') {
            $row=$box->open($draft['key']);
            echo '<h2>'.esc_html(ucfirst($draft['operation']).' · '.$row['subject']).'</h2>';
            if ($draft['operation']==='forward') echo '<p>The original body will be included when you send.</p>';
        }
        echo '<p>'.esc_html(CM_FIDO_Mail_Policy::WARNING).'</p>';
        self::form('compose',$draft['id'] ?? '',$draft['revision'] ?? 0);
        echo '<input type="hidden" name="operation" value="'.esc_attr($draft['operation']).'">'
            .'<input type="hidden" name="source" value="'.esc_attr($draft['key']).'">';
        $contacts=$workspace->contacts();
        if ($contacts) {
            echo '<p><label>Address book <select name="contact"><option value="">Choose a contact</option>';
            foreach ($contacts as $id=>$contact) {
                echo '<option value="'.esc_attr($id).'">'.esc_html($contact['label'].' · '.$contact['mode']).'</option>';
            }
            echo '</select></label> <button name="editor_action" value="contact">Use contact</button></p>';
        }
        self::addressFields($draft['port'],$draft['to']);
        echo '<p>Enter a Packet, JS8 or APRS port and check available modes. Use 0 for the original port or a service without a radio port.</p>'
            .'<button name="editor_action" value="refresh">Check modes</button>';
        self::chooseMode($modes,$draft['mode']);
        if (!$modes) echo '<p>No delivery modes are available at this port for this action.</p>';
        if ($draft['operation']==='compose') {
            echo '<p><label>Subject <input name="subject" maxlength="128" value="'.esc_attr($draft['subject']).'"></label></p>';
        }
        echo '<p><label for="cm-fido-editor-body">Message</label><br><textarea id="cm-fido-editor-body" name="body" cols="62" rows="9">'.esc_textarea($draft['body']).'</textarea></p>'
            .'<p><button name="editor_action" value="save">Save draft</button> <button name="editor_action" value="send">Send message</button></p></form>';
    }
}
