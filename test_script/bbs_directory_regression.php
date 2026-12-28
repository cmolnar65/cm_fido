<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || !getenv('CM_FIDO_TEST_WP_ROOT')) {
    exit(2);
}
$_SERVER['SERVER_NAME'] = $_SERVER['HTTP_HOST'] = 'localhost';
require getenv('CM_FIDO_TEST_WP_ROOT') . '/wp-load.php';
require_once dirname(__DIR__) . '/worker/class-cm-fido-packet-terminal-data.php';
require_once dirname(__DIR__) . '/worker/class-cm-fido-packet-terminal-auth.php';
require_once dirname(__DIR__) . '/worker/class-cm-fido-packet-terminal-session.php';

function directory_check(bool $pass, string $label): void
{
    if (!$pass) {
        throw new RuntimeException('FAIL: ' . $label);
    }
    echo "PASS: $label\n";
}

function directory_fixture(string $date, string $stations): string
{
    return "R:261218/1752Z 123@F1OYP.EU\r\n\r\n CALLS OF WORLD PACKET-RADIO BBS\r\n"
        . " In this BBS update : $date ---> 3 BBS\r\n"
        . "Call *  WP-Hroute - ax25 dns/IP/udp port soft City\r\n\r\n"
        . "--EUROPE\r\nGREECE: 3\r\nCall Hroute - ax25 port soft City\r\n\r\n"
        . $stations . "\r\n\r\nTo continue to feed and update this bbs listing\r\nVy 73 de Tester - F1OYP /ea7\r\n";
}

add_filter('pre_option_' . CM_FIDO_Settings::OPTION_NAME, static fn() => ['enable_packet_mail' => 1]);
wp_set_current_user((int) (get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID'])[0] ?? 0));
directory_check(current_user_can('manage_options'), 'Disposable administrator');
directory_check(CM_FIDO_BBS_Directory::install(), 'Directory schema installed');
directory_check(CM_FIDO_BBS_Directory::edition('WORLD BBS LISTING DEC.2026') === 202612
    && CM_FIDO_BBS_Directory::edition('WORLD BBS LISTING SEPT.2026') === 202609
    && CM_FIDO_BBS_Directory::edition('Re: WORLD BBS LISTING DEC.2026') === 0, 'December and September headers, no replies');

$entries = CM_FIDO_BBS_Directory::accessEntries('SV1AAA', [
    'SV1AAA * SV1AAA.#.GRC.EU bbs.example.test 6300 2-6L Test City',
    '203.0.113.10 8010 5 Test City',
    'SV1AAA.GRC.EU 6L 29 palms',
    'SV1AAA.GRC.EU - test town',
    'SV1AAA.GRC.EU - 29 palms',
    'SV1AAA.GRC.EU - st.paul',
    'SV1AAA.GRC.EU 8100 6R another town',
    'SV1AAA.GRC.EU bbs.example.test 6L',
    'SV1AAA.GRC.EU [2001:db8::a]:9 -',
    'SV1AAA - - -',
]);
directory_check($entries === [
    ['route' => 'SV1AAA.#.GRC.EU', 'host' => 'bbs.example.test', 'port' => '6300', 'software' => '2-6L', 'city' => 'Test City'],
    ['route' => '', 'host' => '203.0.113.10', 'port' => '8010', 'software' => '5', 'city' => 'Test City'],
    ['route' => 'SV1AAA.GRC.EU', 'host' => '', 'port' => '', 'software' => '6L', 'city' => '29 palms'],
    ['route' => 'SV1AAA.GRC.EU', 'host' => '', 'port' => '', 'software' => '', 'city' => 'test town'],
    ['route' => 'SV1AAA.GRC.EU', 'host' => '', 'port' => '', 'software' => '', 'city' => '29 palms'],
    ['route' => 'SV1AAA.GRC.EU', 'host' => '', 'port' => '', 'software' => '', 'city' => 'st.paul'],
    ['route' => 'SV1AAA.GRC.EU', 'host' => '', 'port' => '8100', 'software' => '6R', 'city' => 'another town'],
    ['route' => 'SV1AAA.GRC.EU', 'host' => 'bbs.example.test', 'port' => '', 'software' => '6L', 'city' => ''],
    ['route' => 'SV1AAA.GRC.EU', 'host' => '2001:db8::a', 'port' => '9', 'software' => '', 'city' => ''],
], 'Access fields keep missing values blank, preserve publisher codes, and handle alternate endpoints');


global $wpdb;
$areas = CM_FIDO_Packet_Bulletins::areas_table();
$bulletins = CM_FIDO_Packet_Bulletins::bulletins_table();
$directory = CM_FIDO_BBS_Directory::table();
$initialized = 'cm_fido_bbs_directory_initialized';
$original = get_option($initialized);
$original_schedule = wp_next_scheduled(CM_FIDO_BBS_Directory::HOOK);
$route_options = [CM_FIDO_Packet_Mail_Settings::OPTION_NAME, CM_FIDO_Packet_Mail_Settings::FORWARDING_OPTION, 'cm_fido_kiss_ports'];
$route_before = array_map('get_option', $route_options);
$profiles = $wpdb->prefix . 'cm_fido_packet_users';
$callsigns = $wpdb->prefix . 'cm_fido_packet_callsigns';
$tables = [$areas, $bulletins, $directory, $profiles, $callsigns];
foreach ($tables as $table) {
    $definition = $wpdb->get_row($wpdb->prepare('SHOW CREATE TABLE %i', $table), ARRAY_N)[1];
    $definition = preg_replace('/ AUTO_INCREMENT=\d+/', '', $definition);
    directory_check($wpdb->query(str_replace('CREATE TABLE', 'CREATE TEMPORARY TABLE', $definition)) !== false,
        'Isolated fixture table ' . $table);
}
delete_option($initialized);
$subscriber = 0;

try {
    $now = '2026-12-29 00:00:00';
    foreach (['BBS', 'OTHER'] as $tag) {
        directory_check($wpdb->insert($areas, ['area_tag' => $tag, 'created_at' => $now, 'updated_at' => $now]) === 1,
            'Created fixture area ' . $tag);
    }
    $insert = static function (string $bid, string $edition, string $body, array $overrides = []) use ($wpdb, $bulletins, $now): int {
        static $number = 0;
        $result = $wpdb->insert($bulletins, $overrides + [
            'area_id' => 1, 'message_number' => ++$number, 'bid_key' => $bid, 'message_type' => 'B',
            'from_field' => 'F1OYP@F1OYP.EAAL.ESP.EU', 'to_area' => 'BBS', 'at_route' => 'WW',
            'subject' => 'WORLD BBS LISTING ' . $edition, 'body' => $body, 'raw_headers' => '', 'raw_message' => $body,
            'source_map_peer' => 'K1ABC-8', 'source_bbs' => 'F1OYP', 'received_at' => $now, 'created_at' => $now,
        ]);
        if ($result !== 1) {
            throw new RuntimeException($wpdb->last_error);
        }
        return (int) $wpdb->insert_id;
    };
    $dec_stations = "SV1AAA* SV1AAA.GRC.EU 6300 Original\n"
        . "\tSV1AAA.#FBB.GRC.EU example.test 8010 Alternate\nSV1BBB SV1BBB.GRC.EU 5 Removed";
    $dec_body = directory_fixture('December 15 2026', $dec_stations);
    $jan_stations = "SV1AAA* SV1AAA.GRC.EU 6300 Updated\nSV1CCC SV1CCC.GRC.EU 6L Added <example>";
    $jan_body = directory_fixture('January 17 2027', $jan_stations);
    $us_stations = "\n\nUNITED STATES OF AMERICA: 9\nCall Hroute - ax25 port soft City\n";
    foreach (range('A', 'I') as $suffix) {
        $us_stations .= "K1BB$suffix K1BB$suffix.USA.NOAM 6300 City\n";
    }
    $feb_body = directory_fixture('February 15 2027', $jan_stations . "\nSV1DDD SV1DDD.GRC.EU 6L February" . $us_stations);

    $dec = $insert('DEC_F1OYP', 'DEC.2026', $dec_body);
    $insert('SEP_F1OYP', 'SEPT.2026', directory_fixture('September 19 2026', $dec_stations));
    $insert('BADDATE', 'JAN.2027', $dec_body);
    $insert('TRUNCATED', 'JAN.2027', strstr($jan_body, 'To continue', true));
    $insert('OTHERAREA', 'JAN.2027', $jan_body, ['area_id' => 2, 'to_area' => 'OTHER']);
    $insert('OTHERFROM', 'JAN.2027', $jan_body, ['from_field' => 'F1OYPX']);
    $insert('LOCAL', 'JAN.2027', $jan_body, ['source_map_peer' => '']);
    $insert('PRIVATE', 'JAN.2027', $jan_body, ['message_type' => 'P']);
    CM_FIDO_BBS_Directory::seedIfNeeded();
    $active = CM_FIDO_BBS_Directory::active();
    directory_check((int) $active['source_id'] === $dec && $active['state'] === 'seeded'
        && CM_FIDO_BBS_Directory::pending($active) === [], 'Upgrade chooses newest valid stored BBS issue by edition');
    directory_check(count(CM_FIDO_BBS_Directory::rows($active)['GREECE|SV1AAA']) === 2, 'Continuation lines stay with the callsign');
    directory_check(CM_FIDO_BBS_Directory::parse(str_replace("Vy 73 de Tester - F1OYP /ea7\r\n", '', $dec_body), 202612) === [],
        'Truncated payload cannot replace an issue');

    CM_FIDO_BBS_Directory::schedule();
    directory_check(wp_next_scheduled(CM_FIDO_BBS_Directory::HOOK) !== false, 'WordPress cron scans automatically');
    $jan = $insert('JAN_F1OYP', 'JAN.2027', $jan_body);
    do_action(CM_FIDO_BBS_Directory::HOOK);
    $issue = CM_FIDO_BBS_Directory::issue($jan);
    directory_check($issue['state'] === 'pending' && (int) CM_FIDO_BBS_Directory::active()['source_id'] === $dec,
        'A new issue waits for review and leaves the published snapshot visible');
    $diff = CM_FIDO_BBS_Directory::diff(CM_FIDO_BBS_Directory::rows($active), CM_FIDO_BBS_Directory::rows($issue));
    directory_check(array_keys($diff['added']) === ['GREECE|SV1CCC'] && array_keys($diff['changed']) === ['GREECE|SV1AAA']
        && array_keys($diff['removed']) === ['GREECE|SV1BBB'], 'One diff contains adds, changes and removals');

    ob_start();
    CM_FIDO_BBS_Directory_Web::renderDiff($issue, $active);
    $html = ob_get_clean();
    directory_check(substr_count($html, '<form ') === 1 && substr_count($html, 'name="decision"') === 2
        && str_contains($html, 'button-primary">Approve All') && str_contains($html, '>Decline</button>')
        && str_contains($html, 'Added &lt;example&gt;'), 'One nonce-bound form offers a primary approval, decline and escaped details');
    preg_match('/name="_wpnonce" value="([^"]+)"/', $html, $nonce);
    directory_check(wp_verify_nonce($nonce[1] ?? '', "cm_fido_bbs_directory_decide_{$jan}_{$dec}") !== false, 'Nonce binds issue and diff baseline');

    $admin = get_current_user_id();
    wp_set_current_user(0);
    directory_check(CM_FIDO_BBS_Directory::decide($jan, $dec, 'approved') === 'invalid', 'Only administrators may approve');
    wp_set_current_user($admin);
    directory_check(CM_FIDO_BBS_Directory::decide($jan, $dec, 'declined') === 'declined'
        && (int) CM_FIDO_BBS_Directory::active()['source_id'] === $dec, 'Decline preserves the published issue');
    $repeat = $insert('COPY_JAN', 'JANUARY 2027', str_replace(' 6300 ', '   6300  ', $jan_body));
    do_action(CM_FIDO_BBS_Directory::HOOK);
    directory_check(CM_FIDO_BBS_Directory::issue($repeat)['state'] === 'ignored', 'Equivalent issue under a different BID does not reopen review');

    $jan_revision = $insert('REV_JAN', 'JAN.2027', str_replace('Updated', 'Corrected', $jan_body));
    $feb = $insert('FEB_F1OYP', 'FEB.2027', $feb_body);
    do_action(CM_FIDO_BBS_Directory::HOOK);
    directory_check(count(CM_FIDO_BBS_Directory::pending($active)) === 2
        && CM_FIDO_BBS_Directory::decide($jan_revision, $dec, 'approved') === 'approved',
        'A corrected issue can be approved as a whole');
    directory_check(CM_FIDO_BBS_Directory::decide($feb, $dec, 'approved') === 'stale'
        && CM_FIDO_BBS_Directory::decide($feb, $jan_revision, 'approved') === 'approved',
        'An approval from a stale baseline requires a fresh review');
    directory_check(CM_FIDO_BBS_Directory::decide($feb, $jan_revision, 'approved') === 'stale',
        'Replaying an approval has no effect');
    $older = $insert('LATE_DEC', 'DEC.2026', str_replace('Original', 'Late older correction', $dec_body));
    do_action(CM_FIDO_BBS_Directory::HOOK);
    $active = CM_FIDO_BBS_Directory::active();
    directory_check((int) $active['source_id'] === $feb && CM_FIDO_BBS_Directory::issue($older)['state'] === 'ignored'
        && !isset(CM_FIDO_BBS_Directory::rows($active)['GREECE|SV1BBB']), 'Approval removes missing entries and older issues cannot roll back');
    directory_check($route_before === array_map('get_option', $route_options), 'Routing and forwarding options remain unchanged');

    $_GET['bbs_search'] = 'SV1DDD';
    ob_start();
    CM_FIDO_BBS_Directory_Web::directory();
    $page = ob_get_clean();
    directory_check(str_contains($page, 'FEB_F1OYP') && str_contains($page, 'SV1DDD') && !str_contains($page, 'SV1AAA'),
        'Caller searches only the published directory');

    $pending_bid = $insert('MAR_F1OYP', 'MAR.2027', directory_fixture('March 15 2027', 'SV1NEW SV1NEW.GRC.EU 6'));
    do_action(CM_FIDO_BBS_Directory::HOOK);
    directory_check(CM_FIDO_BBS_Directory::issue($pending_bid)['state'] === 'pending', 'New issue is pending during caller lookup');

    // Exercise authentic signed-in caller entry points with a non-admin Packet profile.
    $login = 'bbsdir_' . wp_generate_password(10, false);
    $password = wp_generate_password(24, false);
    $user = wp_insert_user(['user_login' => $login, 'user_pass' => $password, 'role' => 'subscriber']);
    directory_check(is_int($user), 'Created disposable regular caller');
    $subscriber = $user;
    directory_check($wpdb->insert($profiles, [
        'user_id' => $subscriber, 'callsign' => 'K7ZXY', 'approval_status' => 'approved', 'updated_at' => $now,
    ]) === 1 && $wpdb->insert($callsigns, [
        'user_id' => $subscriber, 'callsign' => 'K7ZXY', 'callsign_key' => 'K7ZXY', 'claim_status' => 'active', 'created_at' => $now,
    ]) === 1 && !user_can($subscriber, 'manage_options'), 'Approved Packet profile has caller privileges only');
    update_user_meta($subscriber, '_cm_fido_terminal_secret', password_hash($password, PASSWORD_DEFAULT));
    wp_set_current_user($subscriber);

    $station = ['node' => 'TEST', 'alias' => 'TEST', 'nodecall' => 'TEST', 'bbs' => 'TEST', 'callsign' => 'TEST', 'welcome' => ''];
    $type = static function (CM_FIDO_Packet_Terminal_Session $session, string $command): string {
        $session->output = '';
        $session->receive($command . "\r");
        return $session->output;
    };
    foreach (['web', 'ssh', 'telnet'] as $transport) {
        $terminal = new CM_FIDO_Packet_Terminal_Session(
            $station, $transport === 'telnet', 'directory-test', false, false, '', $transport === 'web' ? $subscriber : 0, $transport
        );
        if ($transport === 'ssh') {
            $terminal->receive("$subscriber 80 25\n");
        } elseif ($transport === 'telnet') {
            $terminal->receive("\xff\xfd\x00\xff\xfb\x00");
            $terminal->receive("$login\r$password\r");
            $type($terminal, 'DISPLAY ANSI');
            directory_check((new ReflectionMethod($terminal, 'effectiveDisplay'))->invoke($terminal) === 'CP437',
                'Telnet negotiated the ANSI CP437 display');
        }
        directory_check(!$terminal->closing && str_contains($type($terminal, 'HELP bbs-directory'), 'BBSLIST'),
            "$transport caller can find BBSLIST in online help");

        $lookup = $type($terminal, 'bbslist sv1dd');
        directory_check(str_contains($lookup, 'SV1DDD - GREECE') && str_contains($lookup, 'FEB_F1OYP')
            && str_contains($lookup, 'SV1DDD.GRC.EU'), "$transport partial callsign finds published station and advertised details");

        $country = $type($terminal, 'BBSLIST United States');
        directory_check(str_contains($country, 'Page 1 of 2') && str_contains($country, 'K1BBH')
            && !str_contains($country, 'K1BBI') && str_contains($country, 'BBSLIST United States 2'),
            "$transport country search provides the next page command");
        $secondPage = $type($terminal, 'BBSLIST United States 2');
        directory_check(str_contains($secondPage, 'Page 2 of 2') && str_contains($secondPage, 'K1BBI') && !str_contains($secondPage, 'K1BBA'),
            "$transport second page shows remaining entries");

        directory_check(str_contains($type($terminal, 'BBS'), 'Connected to BBS')
            && str_contains($type($terminal, 'BBSLIST Greece'), 'SV1DDD')
            && str_contains($type($terminal, 'BBSLIST SV1NEW'), 'No World BBS Directory matches.')
            && str_contains($type($terminal, 'HELP'), 'BBSLIST'),
            "$transport Packet BBS lists only approved data and advertises the command in native help");
    }
    wp_set_current_user(0);
    $guest = new CM_FIDO_Packet_Terminal_Session($station, false, '', false, false, '', 0, 'ssh');
    $guest->receive("0 80 25\n");
    directory_check(str_contains($type($guest, 'BBSLIST SV1DDD'), 'Sign in as an approved caller'), 'Guest cannot search the terminal directory');

    $wpdb->query($wpdb->prepare('DELETE FROM %i', $directory));
    $wpdb->query($wpdb->prepare('DELETE FROM %i', $bulletins));
    delete_option($initialized);
    CM_FIDO_BBS_Directory::seedIfNeeded();
    directory_check(CM_FIDO_BBS_Directory::active() === null, 'First run with no bulletin publishes nothing');
    $first = $insert('FIRST_LATER', 'FEB.2027', $feb_body);
    do_action(CM_FIDO_BBS_Directory::HOOK);
    directory_check(CM_FIDO_BBS_Directory::issue($first)['state'] === 'pending',
        'If no issue was stored during upgrade, the first later receipt requires approval');
} finally {
    if (!$original_schedule) {
        wp_clear_scheduled_hook(CM_FIDO_BBS_Directory::HOOK);
    }
    foreach (array_reverse($tables) as $table) {
        $wpdb->query($wpdb->prepare('DROP TEMPORARY TABLE %i', $table));
    }
    if ($subscriber) {
        require_once ABSPATH . 'wp-admin/includes/user.php';
        wp_delete_user($subscriber);
    }
    if ($original === false) {
        delete_option($initialized);
    } else {
        update_option($initialized, $original, false);
    }
}
