<?php
include "../../inc/includes.php";
include "../../inc/api_auth.php";

api_handle_preflight();
require_api_auth_or_session();

/**
 * Pay period an expense falls in: the 1st-14th belong to the paycheck on the 1st,
 * the 15th-end of month to the paycheck on the 15th (same Y-m-01 / Y-m-15 keys
 * vnd_pay_period_bill_date_passed.paycheck_date uses).
 */
function expense_paycheck_date($date) {
    $ts = strtotime((string)$date);
    if ($ts === false) {
        return null;
    }
    return intval(date("d", $ts)) < 15 ? date("Y-m-01", $ts) : date("Y-m-15", $ts);
}

/** is_enabled = yes/1 means still unpaid; no/0 means marked paid. */
function expense_is_marked_paid($isEnabled) {
    $value = strtolower(trim((string)$isEnabled));
    return $value === '0' || $value === 'no';
}

$sql = "SELECT vnd_id, vnd_bill, vnd_frequency_value, amount, watch_flag, is_future
        FROM vnd_bills
        WHERE is_future = 1
        ORDER BY vnd_frequency_value";

$rows = getQuery($sql, array());
$expenses = array();

// (bill_id, paycheck_date) isn't unique in the passed table, so use the lowest id, like Bills::loadBillDatesByUserID.
// SELECT * so this keeps working on a database that hasn't run the unmark_later migration yet.
$paidSql = "SELECT *
            FROM vnd_pay_period_bill_date_passed
            WHERE bill_id = :bill_id AND paycheck_date = :paycheck_date
            ORDER BY id
            LIMIT 1";

if ($rows) {
    foreach ($rows as $row) {
        $paycheckDate = expense_paycheck_date($row['vnd_frequency_value']);
        $isPaid = false;
        $unmarkLater = false;
        if ($paycheckDate) {
            $passed = getQuerySingle($paidSql, array(
                'bill_id' => $row['vnd_id'],
                'paycheck_date' => $paycheckDate,
            ));
            if ($passed) {
                $isPaid = expense_is_marked_paid($passed['is_enabled']);
                $unmarkLater = $isPaid && !empty($passed['unmark_later']);
            }
        }

        $expenses[] = array(
            'vnd_id' => intval($row['vnd_id']),
            'vnd_bill' => $row['vnd_bill'],
            'vnd_frequency_value' => $row['vnd_frequency_value'],
            'amount' => floatval($row['amount']),
            'watch_flag' => intval($row['watch_flag']),
            'paycheck_date' => $paycheckDate,
            'is_paid' => $isPaid,
            'unmark_later' => $unmarkLater,
        );
    }
}

api_json_response(array('expenses' => $expenses));
