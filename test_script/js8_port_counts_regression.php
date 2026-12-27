<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || !getenv('CM_FIDO_TEST_WP_ROOT')) exit(2);
$state = sys_get_temp_dir() . '/cm-fido-js8-counts-' . bin2hex(random_bytes(8));
mkdir($state, 0700);
define('CM_FIDO_JS8_STATE_DIR', $state);
require getenv('CM_FIDO_TEST_WP_ROOT') . '/wp-load.php';
$cards = [];
foreach ([9=>'js8', 11=>'js8modem', 14=>'js8net', 18=>'js8'] as $number=>$driver) {
    $cards[$number] = ['portnum'=>$number,'id'=>'Fixture '.$number,'driver'=>$driver,'enabled'=>true,
        'host'=>'127.0.0.1','tcpport'=>18000+$number,'channel'=>0,'listen_only'=>true];
}
add_filter('pre_option_cm_fido_kiss_ports', static fn()=> $cards);
$rows = [];
foreach ($cards as $number=>$card) {
    $rows[] = ['port'=>$number,'driver'=>$card['driver'],'host'=>$card['host'],
        'tcpport'=>$card['tcpport'],'channel'=>0,'listen_only'=>true,
        'endpoint_enabled'=>true,'connection_state'=>$number===18?'waiting':'connected',
        'received_frames'=>match($number){9=>90,11=>110,14=>0,18=>25}];
}
$render = static function () use ($state): string {
    ob_start();
    (new ReflectionMethod(CM_FIDO_Messages::class, 'render_kiss_ports'))->invoke(null);
    return ob_get_clean();
};
$check = static function (bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException('FAIL: '.$label);
    echo "PASS: $label\n";
};
try {
    file_put_contents($state.'/status.json', json_encode(['updated_at'=>gmdate('c'),'running'=>true,'ports'=>$rows]));
    $html=$render();
    foreach ([9=>'90',11=>'110',14=>'0',18=>'—'] as $number=>$expected) {
        preg_match('~<tr>\s*<th[^>]*>.*?Fixture '. $number .'.*?</th>(.*?)</tr>~s', $html, $match);
        $check(isset($match[1]) && str_contains($match[1], '<td>'.$expected.'</td>'), 'Rendered port '.$number.' received count '.$expected);
    }
    file_put_contents($state.'/status.json', json_encode(['updated_at'=>gmdate('c',time()-30),'running'=>true,'ports'=>$rows]));
    $html=$render();
    $check(!str_contains($html,'<td>90</td>') && !str_contains($html,'<td>110</td>'), 'Stale JS8 status cannot show live counts');
} finally {
    @unlink($state.'/status.json');
    @rmdir($state);
}
