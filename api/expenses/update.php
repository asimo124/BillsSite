<?php
include "../../inc/includes.php";
include "../../inc/api_auth.php";

api_handle_preflight();
require_api_auth_or_session();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    api_json_response(array('message' => 'Method not allowed'), 405);
}

$body = api_read_json_body();
$items = isset($body['items']) && is_array($body['items']) ? $body['items'] : array();

if (count($items) === 0) {
    api_json_response(array('message' => 'No expenses to update'), 400);
}

$queryUpdate = "
UPDATE vnd_bills
SET vnd_bill = COALESCE(:vnd_bill, vnd_bill),
    vnd_frequency_value = :vnd_frequency_value,
    amount = :amount,
    watch_flag = :watch_flag
WHERE vnd_id = :vnd_id
  AND is_future = 1";

$sthUpdate = $db_conn->prepare($queryUpdate);

// unmark_later only applies while the expense is marked paid (is_enabled = 0) for its pay period.
$queryUnmarkLater = "
UPDATE vnd_pay_period_bill_date_passed
SET unmark_later = :unmark_later
WHERE bill_id = :bill_id
  AND paycheck_date = :paycheck_date
  AND is_enabled = 0";

$sthUnmarkLater = $db_conn->prepare($queryUnmarkLater);

foreach ($items as $item) {
    $vnd_id = isset($item['vnd_id']) ? intval($item['vnd_id']) : 0;
    if ($vnd_id <= 0) {
        continue;
    }

    $freq_val = isset($item['vnd_frequency_value']) ? trim($item['vnd_frequency_value']) : '';
    if (!validateTags($freq_val)) {
        api_json_response(array('message' => 'You have entered invalid content. Please re-enter'), 400);
    }
    $freq_val = strip_tags($freq_val);

    // Optional rename: only applied when a non-empty name is sent.
    $bill_name = null;
    if (isset($item['vnd_bill'])) {
        $bill_name = trim($item['vnd_bill']);
        if (!validateTags($bill_name)) {
            api_json_response(array('message' => 'You have entered invalid content. Please re-enter'), 400);
        }
        $bill_name = strip_tags($bill_name);
        if ($bill_name === '') {
            api_json_response(array('message' => 'Description cannot be empty.'), 400);
        }
    }

    $sthUpdate->execute(array(
        'vnd_bill' => $bill_name,
        'vnd_frequency_value' => $freq_val,
        'amount' => isset($item['amount']) ? floatval($item['amount']) : 0,
        'watch_flag' => !empty($item['watch_flag']) ? 1 : 0,
        'vnd_id' => $vnd_id,
    ));

    // Sent only for marked-paid expenses, with the paycheck_date the list returned.
    if (array_key_exists('unmark_later', $item)) {
        $paycheck_date = isset($item['paycheck_date']) ? trim((string)$item['paycheck_date']) : '';
        if (preg_match('/^\d{4}-\d{2}-(01|15)$/', $paycheck_date)) {
            $sthUnmarkLater->execute(array(
                'unmark_later' => !empty($item['unmark_later']) ? 1 : 0,
                'bill_id' => $vnd_id,
                'paycheck_date' => $paycheck_date,
            ));
        }
    }
}

api_json_response(array(
    'message' => 'You have updated your Future Expenses.',
));
