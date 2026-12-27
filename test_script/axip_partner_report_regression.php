<?php
declare(strict_types=1);
$dir = sys_get_temp_dir().'/axip-report-'.bin2hex(random_bytes(8));
mkdir($dir,0700);
try {
    file_put_contents($dir.'/wp-load.php', <<<'FIXTURE'
<?php
define('ARRAY_A','ARRAY_A');
function get_option($name,$default) {
    return ['port1'=>['udp_ports'=>[['port'=>10093]],'maps'=>[
        ['callsign'=>'KC2NJV-11','address'=>'node.example','port'=>10093,'password'=>'SECRET'],
        ['callsign'=>'W1XYZ','address'=>'SECRET']]]];
}
class CM_FIDO_Packet_Mail_Settings {
    static function configured_outgoing_routes() {
        return [['callsign'=>'KC2NJV','interval'=>900,'connect_script'=>"C 1 KC2NJV-8|BBS\nEXPECT SECRET\nSECRET",
            'password'=>'SECRET'],['callsign'=>'W1XYZ','connect_script'=>'SECRET']];
    }
}
$wpdb = new class {
    public $prefix='test_', $last_error='';
    function suppress_errors($value) {}
    function prepare($sql,...$args) {
        if (!str_starts_with($sql,'SELECT ') || str_contains($sql,'payload')) throw new Exception('Unsafe query');
        return $sql;
    }
    function get_results($sql,$mode) { return [['peer'=>'KC2NJV-8']]; }
};
FIXTURE);
    $process = proc_open([PHP_BINARY,dirname(__DIR__).'/scripts/axip-partner-report.php',$dir,'localhost'],
        [1=>['pipe','w']],$pipes);
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $data = json_decode($output,true,10,JSON_THROW_ON_ERROR);
    if (proc_close($process) || str_contains($output,'SECRET') || count($data['requested'])!==5
        || count($data['maps'])!==1 || $data['maps'][0]['callsign']!=='KC2NJV-11'
        || $data['partners'][0]['script']!==['C 1 KC2NJV-8','BBS','EXPECT [omitted]','[omitted]']
        || $data['partners'][0]['interval']!==900 || !$data['unresolved_latest_50']) {
        throw new RuntimeException('Partner report scope or redaction failed');
    }
    echo "PASS: five partner defaults, SSID variants, redaction and read-only recovery reporting\n";
} finally {
    unlink($dir.'/wp-load.php');
    rmdir($dir);
}
