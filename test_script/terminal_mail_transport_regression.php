<?php
declare(strict_types=1);

// Exercise WordPress' bundled mailer without connecting to any server.
if (PHP_SAPI !== 'cli' || !getenv('CM_FIDO_TEST_WP_ROOT')) exit(2);
define('ABSPATH', rtrim(getenv('CM_FIDO_TEST_WP_ROOT'),'/').'/');
foreach (['Exception','PHPMailer','SMTP'] as $name) {
    require_once ABSPATH.'wp-includes/PHPMailer/'.$name.'.php';
}
require_once dirname(__DIR__).'/includes/trait-cm-fido-account-security.php';
final class TestTerminalMailer { use CM_FIDO_Account_Security; }
foreach (['mail','sendmail','qmail'] as $mode) {
    $mailer = new PHPMailer\PHPMailer\PHPMailer(true);
    $mailer->Mailer = $mode;
    TestTerminalMailer::terminalMailer($mailer);
    if ($mailer->Mailer !== 'smtp' || $mailer->Host !== '127.0.0.1' || $mailer->Port !== 25 ||
        $mailer->SMTPAuth || $mailer->SMTPAutoTLS || $mailer->SMTPSecure !== '' ||
        $mailer->Timeout !== 5 || $mailer->getSMTPInstance()->Timelimit !== 8) exit(1);
    echo "PASS $mode selects bounded loopback SMTP\n";
}
$mailer = new PHPMailer\PHPMailer\PHPMailer(true);
$mailer->isSMTP();
$mailer->Host = 'smtp.example.invalid';
$mailer->Port = 587;
$mailer->SMTPAuth = true;
$mailer->SMTPSecure = 'tls';
$before = clone $mailer;
TestTerminalMailer::terminalMailer($mailer);
if ($before != $mailer) exit(1);
echo "PASS existing WordPress SMTP configuration preserved\n";
