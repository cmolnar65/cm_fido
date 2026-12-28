<?php
declare(strict_types=1);
defined('ABSPATH') || exit;

/** Private saved contacts and message drafts shared by the web and terminal editors. */
final class CM_FIDO_Mail_Workspace
{
    private const MAX_CONTACTS = 100;
    private const MAX_DRAFTS = 20;

    public function __construct(private readonly CM_FIDO_Mailbox $box)
    {
    }

    public static function identifier(string $value): bool
    {
        return preg_match('/^[a-f0-9]{12}$/D',$value) === 1;
    }

    public static function mode(string $value): string
    {
        foreach (CM_FIDO_Mail_Policy::MODES as $mode) {
            if (strcasecmp(trim($value),$mode)===0) return $mode;
        }
        return '';
    }

    public static function radioMode(string $mode): bool
    {
        return in_array($mode,['Packet','JS8','APRS'],true);
    }

    public static function address(string $mode,string $value): bool
    {
        if ($value==='' || strlen($value)>256 || !CM_FIDO_Plain_Text::valid($value,false)) return false;
        return match ($mode) {
            'Packet'=>preg_match('/^[A-Z0-9]{1,10}(?:@(?!(?:JS8)$)[A-Z0-9.#-]{1,128})?$/iD',$value)===1,
            'JS8'=>CM_FIDO_JS8_Received::hearingCall(strtoupper($value)),
            'APRS'=>preg_match('/^[A-Z0-9]{1,6}(?:-(?:[0-9]|1[0-5]))?$/iD',$value)===1,
            'Internet'=>CM_FIDO_ISP_Mail::address($value),
            'FTN'=>preg_match('~^[^@]{1,36}@[0-9]{1,5}:[0-9]{1,5}/[0-9]{1,5}(?:\.[0-9]{1,5})?$~D',$value)===1,
            'Winlink'=>is_email($value)!==false || preg_match('/^[A-Z0-9]{1,10}(?:-(?:[1-9]|1[0-5]))?$/iD',$value)===1,
            'QWKnet'=>preg_match('~^(?:serve-)?[A-Z0-9]{1,8}/[A-Z0-9][A-Z0-9 ._-]{0,24}(?:@[A-Z0-9]{1,8})?$~iD',$value)===1,
            'Local'=>strcasecmp($value,'SYSOP')===0,
            default=>false,
        };
    }

    private function option(string $collection): string
    {
        return 'cm_fido_mail_'.$collection.'_'.str_replace(':','_',$this->box->workspaceOwner());
    }

    private static function read(string $option): array
    {
        global $wpdb;
        // Terminal workers can keep option caches for the life of a connection.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read current drafts and their revisions across terminal and browser sessions.
        $stored = $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name=%s',$wpdb->options,$option));
        if ($wpdb->last_error!=='') throw new RuntimeException('Cannot read saved mail data.');
        $records = maybe_unserialize($stored);
        return is_array($records)?$records:[];
    }

    private function change(string $collection,callable $edit): mixed
    {
        global $wpdb;
        $option = $this->option($collection);
        $lock = 'cm_fido_mail_edit_'.md5($wpdb->options.':'.$option);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Acquire the connection-owned advisory lock before reading or changing shared state.
        if ((string)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,2)',$lock))!=='1') {
            throw new RuntimeException('Saved mail data is busy. Try again.');
        }
        try {
            $original = $records = self::read($option);
            $result = $edit($records);
            if ($original!==$records) {
                self::write($option,$records);
            }
            return $result;
        } finally {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Release the advisory lock on the same connection that acquired it.
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));
        }
    }

    private static function write(string $option,array $records): void
    {
        global $wpdb;
        // All writers for this owner and collection take the same lock.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Write the option on the locked connection, then invalidate the option caches.
        $saved = $wpdb->query($wpdb->prepare(
            "INSERT INTO %i (option_name,option_value,autoload) VALUES (%s,%s,'no')
             ON DUPLICATE KEY UPDATE option_value=VALUES(option_value)",
            $wpdb->options,$option,maybe_serialize($records)));
        if ($saved===false) throw new RuntimeException('Cannot update saved mail data.');
        wp_cache_delete($option,'options');
    }

    private static function current(array $records,string $id,int $revision): array
    {
        if (!self::identifier($id) || !isset($records[$id]) || $records[$id]['revision']!==$revision) {
            throw new RuntimeException('Saved entry changed or is unavailable. Reopen it before editing.');
        }
        return $records[$id];
    }

    private static function save(array &$records,string $id,int $revision,array $entry,int $limit): array
    {
        if ($id!=='') self::current($records,$id,$revision);
        else {
            $revision=0;
            if (count($records)>=$limit) throw new RuntimeException('Saved entry limit reached. Delete an unused entry.');
            do { $id=bin2hex(random_bytes(6)); } while (isset($records[$id]));
        }
        $records[$id] = $entry + ['revision'=>$revision+1,'updated'=>time()];
        return ['id'=>$id] + $records[$id];
    }

    public function contacts(): array
    {
        $rows = self::read($this->option('contacts'));
        uasort($rows,static fn($a,$b)=>strnatcasecmp($a['label'],$b['label']));
        return $rows;
    }

    public function contact(string $id): array
    {
        $rows = $this->contacts();
        if (!self::identifier($id) || !isset($rows[$id])) throw new RuntimeException('Contact unavailable.');
        return $rows[$id];
    }

    public function saveContact(string $id,int $revision,string $label,string $mode,int $port,string $to): array
    {
        $label = trim($label);
        $to = trim($to);
        $mode = self::mode($mode);
        if ($label==='' || strlen($label)>64 || !CM_FIDO_Plain_Text::valid($label,false)
            || !self::address($mode,$to) || $port<0 || $port>255 || (!self::radioMode($mode) && $port!==0)) {
            throw new RuntimeException('Check the contact name, mode, port and destination.');
        }
        return $this->change('contacts',static function (array &$rows) use ($id,$revision,$label,$mode,$port,$to): array {
            return self::save($rows,$id,$revision,compact('label','mode','port','to'),self::MAX_CONTACTS);
        });
    }

    public function drafts(): array
    {
        $records = self::read($this->option('drafts'));
        uasort($records,static fn($a,$b)=>$b['updated']<=>$a['updated']);
        $drafts = [];
        foreach ($records as $id=>$record) {
            $summary = ['id'=>(string)$id,'revision'=>$record['revision'],'updated'=>$record['updated']];
            if (!empty($record['submitting'])) {
                $drafts[]=$summary+['uncertain'=>true];
                continue;
            }
            try {
                $this->box->checkEditor($record);
                $summary += ['operation'=>$record['operation'],'mode'=>$record['mode'],'subject'=>$record['subject']];
            } catch (RuntimeException $error) {
                // The owner can remove a draft whose origin message or permission has expired.
                $summary['restricted'] = true;
            }
            $drafts[] = $summary;
        }
        return $drafts;
    }

    public function draft(string $id): array
    {
        $records = self::read($this->option('drafts'));
        if (!self::identifier($id) || !isset($records[$id])) throw new RuntimeException('Draft unavailable.');
        $draft = $records[$id];
        if (!empty($draft['submitting'])) throw new RuntimeException('Check Sent Mail before removing this draft. Its last send outcome is uncertain.');
        $this->box->checkEditor($draft);
        return ['id'=>$id] + $draft;
    }

    public static function editorFields(array $values): array
    {
        $draft = array_intersect_key($values,array_flip(['operation','key','mode','port','to','subject','body'])) + [
            'operation'=>'compose','key'=>'','mode'=>'','port'=>0,'to'=>'','subject'=>'','body'=>'',
        ];
        foreach (['operation','key','mode','to','subject','body'] as $field) {
            if (!is_string($draft[$field])) throw new RuntimeException('Invalid message fields.');
        }
        if (!in_array($draft['operation'],['compose','reply','forward'],true)
            || ($draft['operation']==='compose' ? $draft['key']!=='' : !preg_match('/^[is][pfialwqg][a-z0-9]{1,32}$/D',$draft['key']))
            || ($draft['mode']!=='' && !in_array($draft['mode'],CM_FIDO_Mail_Policy::MODES,true))
            || !is_int($draft['port']) || $draft['port']<0 || $draft['port']>255
            || strlen($draft['to'])>256 || !CM_FIDO_Plain_Text::valid($draft['to'],false)
            || strlen($draft['subject'])>128 || !CM_FIDO_Plain_Text::valid($draft['subject'],false)
            || strlen($draft['body'])>65536 || !CM_FIDO_Plain_Text::valid($draft['body'])) {
            throw new RuntimeException('Check mode, port, destination, subject and message length.');
        }
        return $draft;
    }

    private static function keepContext(array $old,array $draft): void
    {
        if ($old['operation']!==$draft['operation'] || $old['key']!==$draft['key']) {
            throw new RuntimeException('Use a new draft to change the original message.');
        }
    }

    public function saveDraft(string $id,int $revision,array $values): array
    {
        $draft = self::editorFields($values);
        $this->box->checkEditor($draft);
        return $this->change('drafts',static function (array &$rows) use ($id,$revision,$draft): array {
            if ($id!=='') {
                $old=self::current($rows,$id,$revision);
                if (!empty($old['submitting'])) throw new RuntimeException('Check Sent Mail before removing this draft. Its last send outcome is uncertain.');
                self::keepContext($old,$draft);
            }
            return self::save($rows,$id,$revision,$draft,self::MAX_DRAFTS);
        });
    }

    public function send(string $id,int $revision,array $values): string
    {
        $draft = self::editorFields($values);
        if ($id==='') return $this->box->submitEditor($draft);
        $this->box->checkEditor($draft);
        $option=$this->option('drafts');
        return $this->change('drafts',function (array &$rows) use ($option,$id,$revision,$draft): string {
            $old=self::current($rows,$id,$revision);
            if (!empty($old['submitting'])) throw new RuntimeException('Check Sent Mail. This draft may already have been submitted.');
            self::keepContext($old,$draft);
            // Persist the claim before delivering so a process failure cannot replay the send.
            $rows[$id]=$draft+['submitting'=>true,'revision'=>$revision,'updated'=>time()];
            self::write($option,$rows);
            try {
                $result=$this->box->submitEditor($draft);
            } catch (RuntimeException $error) {
                // Mailbox validation and native queue failures return a definitive rejection.
                unset($rows[$id]['submitting']);
                self::write($option,$rows);
                throw $error;
            }
            unset($rows[$id]);
            return $result;
        });
    }

    public function delete(string $collection,string $id,int $revision): void
    {
        if (!in_array($collection,['contacts','drafts'],true)) throw new RuntimeException('Unknown collection.');
        $this->change($collection,static function (array &$rows) use ($id,$revision): void {
            self::current($rows,$id,$revision);
            unset($rows[$id]);
        });
    }
}
