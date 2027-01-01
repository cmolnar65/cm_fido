<?php
declare(strict_types=1);

// Run with the plugin active in disposable WordPress. All database rows are SELECT literals.
if (PHP_SAPI !== 'cli' || !getenv('CM_FIDO_TEST_WP_ROOT')) exit(2);
$_SERVER['SERVER_NAME'] = $_SERVER['HTTP_HOST'] = 'localhost';
require getenv('CM_FIDO_TEST_WP_ROOT') . '/wp-load.php';

function checkMessageRendering(bool $condition, string $label): void
{
    if (!$condition) throw new RuntimeException($label);
    echo "PASS: $label\n";
}

foreach ([false, true] as $combined) {
    $tag = $combined ? 'pre' : 'div';
    $class = $combined ? 'cm-fido-mailbox-body' : 'cm-fido-message-body';
    $prefix = $combined ? "\n" : '';
    $literal = "\nA &amp; &#27; <b> \"quote\"";
    $escaped = "\nA &amp;amp; &amp;#27; &lt;b&gt; &quot;quote&quot;";
    ob_start();
    CM_FIDO_ANSI_Web::body($literal, null, $combined);
    $html = ob_get_clean();
    checkMessageRendering($html === "<$tag class=\"$class\">$prefix$escaped</$tag>",
        "$tag preserves literal entities and a leading newline");

    ob_start();
    CM_FIDO_ANSI_Web::body("\e[31mRed\e[0m" . $literal, null, $combined);
    $html = ob_get_clean();
    checkMessageRendering(str_contains($html, "<$tag class=\"$class ansi-art\" data-panel=\"ansi\">$prefix")
        && str_contains($html, 'data-panel="plain" hidden>')
        && str_contains($html, 'data-panel="original" hidden>')
        && !str_contains($html, "\e") && !str_contains($html, '<b>')
        && substr_count($html, '&amp;#27;') === 3,
        "$tag escapes each ANSI, plain and original view");
}

global $wpdb;
foreach ([false, true] as $packet) {
    $names = $packet ? ['from_field', 'to_field'] : ['from_name', 'to_name'];
    foreach (["O'Brian", '50%', 'a_b', 'a\\b'] as $term) {
        $_GET = wp_slash(['find'=>$term, 'sort'=>'Oldest']);
        [$where, $order] = CM_FIDO_Mailbox_UI::inboxFilters($packet, [], false);
        // Use the same nested preparation as the reader, including LIKE placeholder escaping.
        $other = str_replace(["'", '%', '_', '\\'], 'X', $term);
        $rows = $wpdb->get_col($wpdb->prepare(
            "SELECT id FROM (SELECT 1 id, %s AS %i, '' AS %i, '' AS subject
             UNION ALL SELECT 2, '', %s, '' UNION ALL SELECT 3, '', '', %s
             UNION ALL SELECT 4, '', '', %s) sample WHERE id>%d $where ORDER BY id $order",
            $term, $names[0], $names[1], $term, $term, $other, 0
        ));
        checkMessageRendering(!$wpdb->last_error && array_map('intval', $rows) === [1,2,3],
            "Literal search for $term in $names[0], $names[1] and subject");
    }
}
