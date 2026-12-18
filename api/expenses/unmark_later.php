<?php
include "../../inc/includes.php";
include "../../inc/api_auth.php";

api_handle_preflight();
require_api_auth_or_session();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    api_json_response(array('message' => 'Method not allowed'), 405);
}

$body = api_read_json_body();
$vnd_id = isset($body['vnd_id']) ? intval($body['vnd_id']) : 0;
$paycheck_date = isset($body['paycheck_date']) ? trim((string)$body['paycheck_date']) : '';
$unmark_later = !empty($body['unmark_later']) ? 1 : 0;

if ($vnd_id <= 0 || !preg_match('/^\d{4}-\d{2}-(01|15)$/', $paycheck_date)) {
    api_json_response(array('message' => 'A valid expense and paycheck date are required.'), 400);
}

// unmark_later only applies while the expense is marked paid (is_enabled = 0) for that pay period.
$sql = "UPDATE vnd_pay_period_bill_date_passed
        SET unmark_later = :unmark_later
        WHERE bill_id = :bill_id
          AND paycheck_date = :paycheck_date
          AND is_enabled = 0";

$stmt = $db_conn->prepare($sql);
$stmt->execute(array(
    'unmark_later' => $unmark_later,
    'bill_id' => $vnd_id,
    'paycheck_date' => $paycheck_date,
));

if ($stmt->rowCount() === 0) {
    // rowCount is 0 both when nothing matches and when the value was already set, so check which.
    $exists = getQuerySingle(
        "SELECT id FROM vnd_pay_period_bill_date_passed
         WHERE bill_id = :bill_id AND paycheck_date = :paycheck_date AND is_enabled = 0
         LIMIT 1",
        array('bill_id' => $vnd_id, 'paycheck_date' => $paycheck_date)
    );
    if (!$exists) {
        api_json_response(array('message' => 'This expense is no longer marked paid for that pay period.'), 409);
    }
}

api_json_response(array(
    'message' => 'Unmark later saved.',
    'unmark_later' => (bool)$unmark_later,
));
