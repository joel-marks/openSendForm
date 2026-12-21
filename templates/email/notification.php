<?php

declare(strict_types=1);

/**
 * HTML part of the submission notification email.
 *
 * Email-client rules apply here, not the admin design system: table layout,
 * inline CSS only, literal hex colours (the one approved exception to
 * tokens.css), system fonts and nothing loaded from outside.
 *
 * @var array{heading:string, rows:list<array{label:string, value:string}>, reply:?string, footer:list<string>, projectUrl:string} $view
 *      Sanitised but NOT escaped: every value must go through $e().
 */

$e = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$font = "font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;";
$cell = $font . 'font-size:15px;line-height:1.5;text-align:left;vertical-align:top;padding:10px 0;'
    . 'border-bottom:1px solid #e5e7eb;word-wrap:break-word;word-break:break-word;';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $e($view['heading']) ?></title>
</head>
<body style="margin:0;padding:0;background-color:#f3f4f6;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#f3f4f6;">
<tr>
<td align="center" style="padding:24px 12px;">
<!--[if mso]><table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0"><tr><td><![endif]-->
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:600px;background-color:#ffffff;">
<tr>
<td style="padding:28px 24px;">
<h1 style="<?= $font ?>margin:0 0 16px 0;font-size:20px;line-height:1.3;color:#111827;text-align:left;"><?= $e($view['heading']) ?></h1>
<table width="100%" cellpadding="0" cellspacing="0" border="0" style="width:100%;border-collapse:collapse;table-layout:fixed;">
<?php foreach ($view['rows'] as $row) : ?>
<tr>
<th scope="row" width="30%" style="<?= $cell ?>width:30%;padding-right:12px;font-weight:600;color:#4b5563;"><?= $e($row['label']) ?></th>
<td style="<?= $cell ?>color:#111827;"><?= nl2br($e($row['value'])) ?></td>
</tr>
<?php endforeach; ?>
<?php if ($view['rows'] === []) : ?>
<tr>
<td style="<?= $cell ?>color:#4b5563;">(no fields were submitted)</td>
</tr>
<?php endif; ?>
</table>
<?php if ($view['reply'] !== null) : ?>
<p style="<?= $font ?>margin:20px 0 0 0;font-size:15px;line-height:1.5;color:#111827;">Reply to this email to respond to <?= $e($view['reply']) ?></p>
<?php endif; ?>
<p style="<?= $font ?>margin:24px 0 0 0;padding-top:12px;border-top:1px solid #d1d5db;font-size:12px;line-height:1.7;color:#6b7280;"><?php foreach ($view['footer'] as $line) : ?><?= $e($line) ?><br><?php endforeach; ?>Powered by <a href="<?= $e($view['projectUrl']) ?>" style="color:#4b5563;text-decoration:underline;">openSendForm</a></p>
</td>
</tr>
</table>
<!--[if mso]></td></tr></table><![endif]-->
</td>
</tr>
</table>
</body>
</html>
