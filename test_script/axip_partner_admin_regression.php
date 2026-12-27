<?php
declare(strict_types=1);
require __DIR__.'/fixtures/fbb_test_database.php';

function partner_check(bool $ok, string $label): void
{
    if (!$ok) throw new RuntimeException("FAIL: $label");
    echo "PASS: $label\n";
}

add_filter('pre_option_cm_fido_packet_forwarding_partners',static fn()=>['bpq:K1ABC'=>[
    'enabled'=>1,'times'=>'0100-2359','connect_script'=>"C 1 K1ABC-8\nBBS\nEXPECT SECRET",
    'bulletins_by_distribution'=>1,'forward_received_bulletins'=>1,'use_b1'=>1,'use_b2'=>0,
]]);
add_filter('pre_option_cm_fido_packet_mail_config',static fn()=>['port1'=>['maps'=>[
    ['callsign'=>'K1ABC-8','address'=>'example.org','persistent_link'=>1,'password'=>'SECRET']
]]]);
add_filter('pre_option_cm_fido_packet_forwarding_status',static fn()=>[
    'published_at'=>time(),'partners'=>['K1ABC'=>['peer'=>'K1ABC-8','state'=>'idle',
        'window_open'=>false,'windows'=>'0100-2359','next_poll'=>time()+1800]],
    'history'=>['K1ABC-8'=>['capability'=>['advertised'=>'B2','selected'=>'B1','at'=>time()],
        'warned_at'=>time(),'failures'=>[['at'=>time(),'phase'=>'waiting_prompt','stage'=>'negotiation',
            'reason'=>'remote_busy','raw'=>'SECRET']]]]
]);
wp_set_current_user(0);
ob_start();
CM_FIDO_AXIP_Partners::render();
partner_check(ob_get_clean()==='', 'anonymous users cannot view diagnostics');
$admins=get_users(['role'=>'administrator','number'=>1,'fields'=>'ID']);
wp_set_current_user((int)$admins[0]);
ob_start();
CM_FIDO_AXIP_Partners::render();
$html=ob_get_clean();
foreach (['0100-2359','Outside window','B2 / B1','Allowed by route rules','Repeated poll reconnects',
    'remote_busy','_wpnonce','cm_fido_axip_partners'] as $label) {
    partner_check(str_contains($html,$label),"partner report shows $label");
}
partner_check(has_action('admin_post_cm_fido_axip_partners') && !has_action('admin_post_nopriv_cm_fido_axip_partners'),
    'export registered only for authenticated requests');
$data=CM_FIDO_AXIP_Partners::collect(['K1ABC-8']);
partner_check(!str_contains($html.json_encode($data),'SECRET') && $data['partners'][0]['live']['window_open']===false
    && $data['partners'][0]['failures'][0]['reason']==='remote_busy', 'private export retains diagnostics without raw credentials');
