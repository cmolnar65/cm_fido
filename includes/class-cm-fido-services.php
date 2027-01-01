<?php
defined('ABSPATH') || exit;

/** Per-caller restrictions supplement site policy. No transmission grant supplies an identity. */
final class CM_FIDO_Services
{
    private const GROUPS = [
        'General BBS' => ['doors'=>'Doors and games', 'chat'=>'Chat'],
        'FidoNet' => ['netmail'=>'Send Netmail', 'echo'=>'Post Echomail'],
        'Internet email' => ['internet'=>'Send Internet email'],
        'JS8' => ['js8'=>'Transmit JS8'],
        'APRS' => ['aprs'=>'Transmit APRS'],
    ];

    public static function station(int $user,int $packet): bool
    {
        global $wpdb;
        $row=$packet?CM_FIDO_BPQ_Import::identity_by_id($packet):($user?CM_FIDO_Terminal_Callers::forWordPress($user):null);
        if (!$row && $user && ($linked=CM_FIDO_Accounts::account(0,$user)) && $linked->packet_id) {
            $row=CM_FIDO_BPQ_Import::identity_by_id((int)$linked->packet_id);
        }
        if (((int)($row->source_flags??0)&16)!==0) return true;
        $user=(int)($row->wordpress_user_id??$user);
        if (!$user && $packet) $user=(int)(CM_FIDO_Accounts::account($packet)->wp_id??0);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Use current station flags and service policy for authorization across workers.
        return $user && (bool)$wpdb->get_var($wpdb->prepare('SELECT bbs_user FROM %i WHERE user_id=%d',$wpdb->prefix.'cm_fido_packet_users',$user));
    }

    // A managed web reservation keeps the packet owner. Ordinary links use the WP owner.
    private static function keys(int $user, int $packet): array
    {
        if ($user && ($native=CM_FIDO_Accounts::native($user))) return ['packet_'.$native];
        if ($packet && $user) {
            $account=CM_FIDO_Accounts::account($packet);
            if (!empty($account->managed) && (int)$account->wp_id===$user) return ['packet_'.$packet];
        }
        $row=$user?CM_FIDO_Terminal_Callers::forWordPress($user):($packet?CM_FIDO_BPQ_Import::identity_by_id($packet):null);
        if ($row) {
            $user=(int)$row->wordpress_user_id;
            $packet=(int)$row->id;
        }
        return array_values(array_filter([$user?'wp_'.$user:'',$packet?'packet_'.$packet:'']));
    }

    private static function read(array $keys): array
    {
        global $wpdb;
        foreach ($keys as $key) {
            // A running worker must see revocations without waiting for its option cache to expire.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Use current station flags and service policy for authorization across workers.
            $raw=$wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name=%s',$wpdb->options,'cm_fido_services_'.$key));
            if ($wpdb->last_error) return ['blocked'=>true];
            if ($raw!==null) {
                $rules=json_decode($raw,true);
                return is_array($rules) && $rules ? $rules : ['blocked'=>true];
            }
        }
        return [];
    }

    public static function allows(string $service,int $user,int $packet=0,?bool $default=null): bool
    {
        if (!$user && !$packet) return $default??true;
        $rules=self::read(self::keys($user,$packet));
        if (!empty($rules['blocked'])) return false;
        if ($default!==null && in_array($service,['aprs','js8','internet'],true)) $default=$rules['legacy_mail']??$default;
        return ($rules[$service]??'inherit')==='inherit' ? ($default??true) : $rules[$service]==='allow';
    }

    private static function radio(array $keys): ?object
    {
        [$kind,$id]=explode('_',$keys[0]);
        $sender=$kind==='wp'?CM_FIDO_Packet_Users::approved_sender_for_user((int)$id)
            :CM_FIDO_Terminal_Callers::packetSender((int)$id);
        return $sender['profile']??null;
    }

    /** Update the flags already consulted by packet mail and forwarding, retaining every unrelated bit. */
    private static function saveRadio(array $keys,array $changes): void
    {
        global $wpdb;
        [$kind,$id]=explode('_',$keys[0]);
        if ($kind==='wp') {
            $changes['updated_at']=current_time('mysql',true);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Use current station flags and service policy for authorization across workers.
            $result=$wpdb->update($wpdb->prefix.'cm_fido_packet_users',$changes,['user_id'=>(int)$id,'approval_status'=>'approved']);
        } else {
            $set=0;
            $clear=0;
            foreach ($changes as $field=>$value) {
                $personal=$field==='permit_email';
                $mask=$personal?0x1000:0x40000;
                if ((bool)$value===$personal) $set|=$mask;
                else $clear|=$mask;
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Use current station flags and service policy for authorization across workers.
            $result=$wpdb->query($wpdb->prepare('UPDATE %i SET source_flags=(COALESCE(source_flags,0) & ~%d) | %d, updated_at=%s
                WHERE id=%d AND wordpress_user_id IS NULL AND approved=1',CM_FIDO_BPQ_Import::users_table(),$clear,$set,current_time('mysql',true),(int)$id));
        }
        if ($result===false) throw new RuntimeException();
        $current=self::radio($keys);
        foreach ($changes as $field=>$value) if (!$current || (int)$current->$field!==$value) throw new RuntimeException();
    }

    public static function save(int $user,int $packet,array $values): void
    {
        if (!current_user_can('manage_options')) throw new RuntimeException();
        $keys=self::keys($user,$packet);
        if (!$keys || ($packet && !CM_FIDO_BPQ_Import::identity_by_id($packet)) || ($user && !get_userdata($user))) throw new RuntimeException();
        $rules=[];
        foreach (self::GROUPS as $fields) foreach ($fields as $key=>$label) {
            if (!in_array($values[$key]??null,['allow','deny','inherit'],true)) throw new RuntimeException();
            $rules[$key]=$values[$key];
        }
        $changes=[];
        foreach (['permit_email','allow_sending_bulls'] as $field) {
            $value=$values[$field]??'keep';
            if ($value==='keep') continue;
            if (!in_array($value,['allow','deny'],true)) throw new RuntimeException();
            $changes[$field]=(int)($value==='allow');
        }
        $prior=self::read($keys);
        if (isset($prior['legacy_mail'])) $rules['legacy_mail']=$prior['legacy_mail'];
        if ($changes) {
            $profile=self::radio($keys);
            if (!$profile) throw new RuntimeException();
            // Keep the pre-edit gateway defaults when the packet permission changes.
            if (isset($changes['permit_email'])) $rules['legacy_mail']??=!empty($profile->permit_email);
        }
        update_option('cm_fido_services_'.$keys[0],wp_json_encode($rules),false);
        if (self::read($keys)!==$rules) throw new RuntimeException();
        if ($changes) self::saveRadio($keys,$changes);
    }

    public static function render(int $user,int $packet,string $url): void
    {
        $keys=self::keys($user,$packet);
        if (!$keys || is_multisite()) return;
        $rules=self::read($keys);
        echo '<h2>Service permissions</h2><p>Account approval, exclusions, area restrictions, station policy and callsign requirements still apply. Listening to JS8 and APRS is independent of sending.</p>';
        echo '<form method="post" action="'.esc_url($url).'"><input type="hidden" name="action" value="cm_fido_accounts"><input type="hidden" name="operation" value="services">';
        wp_nonce_field('cm_fido_accounts');
        echo '<input type="hidden" name="packet" value="'.esc_attr((string)$packet).'"><input type="hidden" name="user" value="'.esc_attr((string)$user).'">';
        echo '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(16rem,1fr));gap:1em">';
        foreach (self::GROUPS as $group=>$fields) {
            echo '<fieldset class="card" style="margin:0"><legend><strong>'.esc_html($group).'</strong></legend>';
            foreach ($fields as $key=>$label) {
                echo '<p><label>'.esc_html($label).'<br><select name="services['.esc_attr($key).']">';
                foreach (['inherit'=>'Use existing permissions','allow'=>'Allow','deny'=>'Deny'] as $value=>$text) {
                    echo '<option value="'.esc_attr($value).'"'.selected($rules[$key]??'inherit',$value,false).'>'.esc_html($text).'</option>';
                }
                echo '</select></label></p>';
            }
            echo '</fieldset>';
        }
        $profile=self::radio($keys);
        echo '<fieldset class="card" style="margin:0"><legend><strong>Packet radio</strong></legend>';
        if (!$profile) echo '<p>An approved callsign is required to change packet permissions.</p>';
        else foreach (['permit_email'=>'Send personal packet mail','allow_sending_bulls'=>'Post packet bulletins'] as $field=>$label) {
            echo '<p><label>'.esc_html($label).'<br><select name="services['.esc_attr($field).']"><option value="keep">Keep current ('.
                (!empty($profile->$field)?'allowed':'denied').')</option><option value="allow">Allow</option><option value="deny">Deny</option></select></label></p>';
        }
        echo '</fieldset>';
        echo '</div><p>Use existing permissions keeps the previous service rules, including Permit Email where applicable. Select Allow or Deny to set a service independently.</p>';
        echo '<button class="button button-primary">Save service permissions</button></form>';

    }
}
