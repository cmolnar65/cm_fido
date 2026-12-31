<?php
// Render the actual web lists against synthetic rows in the disposable WordPress fixture.
if (PHP_SAPI !== 'cli' || !defined('ABSPATH') || !getenv('CM_FIDO_TEST_WP_ROOT')) exit(2);
wp_set_current_user($id);
$area = (object)['id'=>801,'area_tag'=>'WEBTEST','display_name'=>'Web test','moderator_user_id'=>$id];
$render = static function (string $class, string $method, ...$args): void {
    (new ReflectionMethod($class, $method))->invoke(null, ...$args);
};
$folder = '';
add_filter('query', static function (string $sql) use (&$folder): string {
    if ($folder === "sysop" && str_contains($sql,"WHERE wordpress_user_id=") && str_contains($sql,"SELECT * FROM")) {
        return "SELECT 801 id,1 approved,0 source_flags, 'approved' caller_state";
    }
    if (str_contains($sql, 'AS bulletin_count')) {
        return "SELECT 801 id,'WEBTEST' area_tag,'Web test' display_name,3 bulletin_count,2 unread_count,'2026-12-01 12:00:00' latest_received_at";
    }
    if (str_contains($sql, 'WHERE message_date_utc IS NULL')) return 'SELECT 1 WHERE 0';
    if (str_contains($sql, 'b.message_date_source,r.bulletin_id')) {
        return "SELECT 1 id,12 message_number,'W1ABC' from_field,'Packet test' subject,'2026-12-01 12:00:00' received_at,NULL message_date_utc,'received' message_date_source,1 is_unread";
    }
    if (str_contains($sql,'WHERE owner_id=') && str_contains($sql, 'LIMIT 41 OFFSET')) {
        $in = "SELECT 'inbound' kind,'W1ABC' source_call,'K0AAA' target_call,'received' state,7 port,100000 created_at,'Hello' body";
        $out = "SELECT 'outbound' kind,'K0AAA' source_call,'W1ABC' target_call,'awaiting_ack' state,7 port,100001 created_at,'Reply' body,1 expires_at";
        return match ($folder) {
            'messages' => $in, 'sent' => $out, default => $in . ',0 expires_at UNION ALL ' . $out,
        };
    }
    if (str_contains($sql,'SELECT id,from_sysop,subject,body,created_at')) {
        return "SELECT 1 id,0 from_sysop,'Contact test' subject,'Hello <img src=x>' body,'2026-12-01 12:00:00' created_at";
    }
    if (str_contains($sql, 'SELECT id,author_name,subject,body,ftn_date')) {
        return "SELECT 42 id,'Tester' author_name,'Pending test' subject,REPEAT('X',180) body,'07 Jun 98  15:03:42' ftn_date";
    }
    return $sql;
});
echo '<main class="cm-fido-netmail">';
$render(CM_FIDO_Packet_Bulletins::class,'render_areas');
$render(CM_FIDO_Packet_Bulletins::class,'render_area',$area);
$render(CM_FIDO_New_Mail::class,'render_areas',[
    (object)['network'=>'packet','area_tag'=>'WEBTEST','display_name'=>'Web test','unread'=>2],
    (object)['network'=>'echo','area_tag'=>'999.HN_TEST','display_name'=>'Health test','unread'=>1],
],false);
$render(CM_FIDO_Mail_Editor::class,'renderDrafts',new CM_FIDO_Mail_Workspace(new CM_FIDO_Mailbox($id)));
foreach (['messages','sent','conversation'] as $folder) CM_FIDO_APRS_Message_Pages::render($folder,'W1ABC');
$entry = ['time'=>100000,'operator'=>'K0AAA','port'=>7,'path'=>['W1ABC','K1XYZ'],'kind'=>'test','attempts'=>1];
$render(CM_FIDO_JS8_Web::class,'renderOutbox',[
    11=>['cancel'=>true,'state'=>'WAITING_RADIO','due'=>100050,'expires'=>100120]+$entry,
    12=>['cancel'=>false,'state'=>'SUBMITTED','reply'=>43]+$entry,
]);
$folder = "sysop";
CM_FIDO_Terminal_Callers::renderWebContact();
$render(CM_FIDO_EchoMail::class,'render_moderation_queue',$area);
echo '</main>';
