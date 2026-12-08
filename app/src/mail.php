<?php
// Sends email through SMTP (Mailtrap). All settings come from the environment;
// the SMTP password is a Secret Manager secret on Cloud Run, never in code.
use PHPMailer\PHPMailer\PHPMailer;

function send_mail(string $to, string $subject, string $text): void
{
    require_once '/var/www/vendor/autoload.php';   // outside the web root

    $host = getenv('SMTP_HOST');
    if (!$host) {
        throw new RuntimeException('SMTP_HOST is not set');
    }
    $mail = new PHPMailer(true);                     // throw on any failure
    $mail->isSMTP();
    $mail->Host = $host;
    $mail->Port = (int) (getenv('SMTP_PORT') ?: 2525);
    if (getenv('SMTP_USER')) {
        $mail->SMTPAuth = true;
        $mail->Username = getenv('SMTP_USER');
        $mail->Password = getenv('SMTP_PASS');
    }
    $mail->Timeout = 10;
    $mail->CharSet = 'UTF-8';
    $mail->setFrom(getenv('MAIL_FROM') ?: 'no-reply@smartassets.test', 'Smart Assets');
    $mail->addAddress($to);
    $mail->Subject = $subject;
    $mail->Body = $text;
    $mail->send();
}