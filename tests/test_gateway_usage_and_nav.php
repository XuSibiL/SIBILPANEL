<?php
/**
 * Regressions for the 3.18.21 fix round:
 *  - Plisio: invoice/status contract and verify_hash (form + JSON callbacks)
 *  - Usage: a sold panel's usage must never be the panel-wide (root) number
 *  - Panel link: an offline panel must not block the meter loop
 *  - Back buttons: page scope comes from the page itself, not the last callback
 */
declare(strict_types=1);

$home = sys_get_temp_dir() . '/sibil-gw-meter-' . getmypid();
@mkdir($home, 0775, true);
file_put_contents($home . '/.env', "PANEL_BOT_TOKEN=123456:TESTTOKEN\n"
    . "PANEL_HOME=$home\nPANEL_PRIMARY_OWNER_ID=1\n"
    . "PANEL_BOT_NAME=Sibil Test\n");
putenv('PANEL_HOME=' . $home);
putenv('PANEL_ENV=' . $home . '/.env');
require __DIR__ . '/../sibil.php';
load_env();
db_bootstrap();
settings_bootstrap();
Tg::$dry = true;
Tg::$outbox = [];

$pass = 0;
$fail = 0;
function okgw(bool $condition, string $label): void
{
    global $pass, $fail;
    if ($condition) {
        ++$pass;
        echo "  ok   $label\n";
        return;
    }
    ++$fail;
    echo "  FAIL $label\n";
}

echo "── Plisio verify_hash ──\n";
$secret = 'secret-key-for-tests';
$fields = [
    'txn_id'      => '5f3268bcb7a85576c50d6307',
    'status'      => 'completed',
    'order_number'=> 'ord-1001',
    'source_amount' => '1.50',
    'source_currency' => 'USD',
];
$sorted = $fields;
ksort($sorted);
$formHash = hash_hmac('sha1', serialize($sorted), $secret);
okgw(plisio_verify_hash($fields + ['verify_hash' => $formHash], '', $secret),
    'form callback signed with sorted serialized payload is accepted');
okgw(!plisio_verify_hash($fields + ['verify_hash' => str_repeat('a', 40)], '', $secret),
    'form callback with a forged hash is rejected');
okgw(!plisio_verify_hash($fields + ['verify_hash' => $formHash], '', 'another-secret'),
    'a hash made with a different secret is rejected');

$jsonBody = json_encode($fields + ['verify_hash' => 'pending']);
$jsonHash = hash_hmac('sha1', json_encode($fields, JSON_UNESCAPED_SLASHES), $secret);
$jsonBody = json_encode($fields + ['verify_hash' => $jsonHash], JSON_UNESCAPED_SLASHES);
okgw(plisio_verify_hash($fields + ['verify_hash' => $jsonHash], $jsonBody, $secret),
    'json callback signed over the body without verify_hash is accepted');
okgw(!plisio_verify_hash($fields + ['verify_hash' => $jsonHash], '', $secret),
    'json hash is not reused as a form hash');

echo "── Plisio status parsing ──\n";
okgw((plisio_operation_body(['data' => ['txn_id' => 'x', 'status' => 'completed']])['status'] ?? '') === 'completed',
    'single operation body is kept');
okgw((plisio_operation_body(['data' => ['operations' => [['txn_id' => 'x']]]])['txn_id'] ?? '') === 'x',
    'operations envelope is unwrapped');
okgw(plisio_operation_body(['data' => []]) === [], 'empty body yields no operation');
$expected = ['fiat_currency' => 'usd', 'fiat_amount' => 2.0];
$payment = ['id' => 1, 'amount' => 100000, 'payload' => json_encode($expected), 'method' => 'plisio',
            'authority' => 'ref', 'status' => 'unpaid', 'order_id' => 1];
okgw(abs(plisio_source_amount($payment) - 2.0) < 0.001,
    'invoice amount comes from the stored usd amount, not toman');
okgw(plisio_source_amount(['id' => 2, 'amount' => 0, 'payload' => '{}', 'method' => 'plisio']) === 0.0,
    'a payment without an amount never creates a zero invoice');

echo "── Sold panel usage source ──\n";
$row = ['id' => 7, 'url' => 'https://panel.example.com', 'api_key' => 'k'];
$client = new PgPanel($row);
try {
    $client->usage(12, '');
    okgw(false, 'usage without a username refuses to read panel-wide stats');
} catch (Throwable $ex) {
    okgw(str_contains($ex->getMessage(), 'username'), 'usage without a username refuses to read panel-wide stats');
}

echo "── Panel link health (no hanging on a dead panel) ──\n";
$row = ['id' => 42, 'url' => 'https://dead.example.com', 'api_key' => 'k'];
okgw(panel_link_offline($row) === false, 'a panel with no history is tried once');
panel_link_note($row, false, 'connection failed: timeout');
okgw(panel_link_offline($row) === true, 'a panel that just failed is skipped inside the cooldown');
okgw(panel_link_offline($row, now_ts() + panel_link_cooldown_seconds() + 1) === false,
    'after the cooldown the panel is tried again');
panel_link_note($row, true);
okgw(panel_link_offline($row) === false, 'a successful call clears the offline flag');

echo "── Back button scope ──\n";
function btnrow(string $data, string $text = 'x'): array
{
    return ['text' => $text, 'callback_data' => $data];
}
okgw(kb_page_scope([[btnrow('home')], [btnrow('menu:buy')]]) === 'user',
    'user pages keep the user scope');
okgw(kb_page_scope([[btnrow('home')], [btnrow('ad:home', '⚙️ پنل مدیریت')]]) === 'user',
    'the admin-panel entry button alone does not make a page an admin page');
okgw(kb_page_scope([[btnrow('ad:u:55')]]) === 'ad',
    'an admin page is detected from its own buttons');
$GLOBALS['panel_nav_scope'] = 'user';
okgw(kb_page_scope([[btnrow('ad:u:55')]]) === 'ad',
    'a stale user scope cannot hijack an admin page back button');
unset($GLOBALS['panel_nav_scope']);

echo "\npassed: $pass   failed: $fail\n";
echo $fail === 0 ? "RESULT: OK\n" : "RESULT: FAIL\n";
exit($fail === 0 ? 0 : 1);
