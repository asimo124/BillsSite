<?php

function disposable_validate_uploaded_csv($uploadedFile) {
    if (!isset($uploadedFile['error']) || $uploadedFile['error'] !== UPLOAD_ERR_OK) {
        $errorMessage = 'No file uploaded or upload error occurred.';
        if (isset($uploadedFile['error'])) {
            switch ($uploadedFile['error']) {
                case UPLOAD_ERR_INI_SIZE:
                case UPLOAD_ERR_FORM_SIZE:
                    $errorMessage = 'File is too large.';
                    break;
                case UPLOAD_ERR_PARTIAL:
                    $errorMessage = 'File upload was interrupted.';
                    break;
                case UPLOAD_ERR_NO_FILE:
                    $errorMessage = 'No file was selected for upload.';
                    break;
            }
        }
        return array('ok' => false, 'message' => $errorMessage);
    }

    $fileExtension = strtolower(pathinfo($uploadedFile['name'], PATHINFO_EXTENSION));
    if (!in_array($fileExtension, array('csv'), true)) {
        return array('ok' => false, 'message' => 'Invalid file type. Please upload a CSV file.');
    }

    return array('ok' => true);
}

function disposable_data_dir() {
    $configured = getenv('DISPOSABLE_INCOME_TRACKER_DATA_DIR');
    if ($configured !== false && $configured !== '') {
        return rtrim($configured, '/');
    }

    return dirname(__FILE__) . '/../data/disposable_income_tracker';
}

function disposable_save_uploaded_csv($uploadedFile) {
    $destinationDir = disposable_data_dir();
    if (!is_dir($destinationDir)) {
        mkdir($destinationDir, 0755, true);
    }

    $destinationPath = $destinationDir . '/disposable_income_tracker_main.csv';
    if (!move_uploaded_file($uploadedFile['tmp_name'], $destinationPath)) {
        if (!copy($uploadedFile['tmp_name'], $destinationPath)) {
            return array('ok' => false, 'message' => 'Failed to save uploaded file.');
        }
    }

    return array('ok' => true, 'path' => $destinationPath);
}

function disposable_read_csv_rows($destinationPath) {
    $rows = array();
    $fh = fopen($destinationPath, 'r');
    if (!$fh) {
        return $rows;
    }
    while ($row = fgetcsv($fh)) {
        $rows[] = $row;
    }
    fclose($fh);
    return $rows;
}

// Replacement cards, as new account number => old account number. Rocket Money
// exports the old card's history again under the new number.
function disposable_replaced_accounts() {
    return array('7595' => '6108');
}

function disposable_clean_description($description) {
    $desc = preg_replace('/[\r\n\t]/', '', trim($description));
    return str_replace('$', '', $desc);
}

// Lowercased because the table's collation compares case-insensitively.
function disposable_transaction_key($accountNumber, $date, $amount, $description) {
    return mb_strtolower(implode('|', array(
        $accountNumber,
        $date,
        number_format((float) $amount, 2, '.', ''),
        $description,
    )), 'UTF-8');
}

// The export pads some of the old card's descriptions with extra spaces, so
// matching across cards ignores repeated spaces.
function disposable_cross_card_key($accountNumber, $date, $amount, $description) {
    return disposable_transaction_key($accountNumber, $date, $amount, preg_replace('/ +/', ' ', $description));
}

// Copies of each transaction held by replaced cards: the larger of the number in
// the table and the number in the file.
function disposable_count_replaced_card_transactions($db_conn, $rows) {
    $oldAccounts = array_values(disposable_replaced_accounts());
    $tableCounts = array();
    $fileCounts = array();

    $stmt = $db_conn->prepare('SELECT account_number, transaction_date, amount, `description`
        FROM dt_transaction WHERE account_number = ?');
    foreach ($oldAccounts as $oldAccount) {
        $stmt->execute(array($oldAccount));
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $item) {
            $key = disposable_cross_card_key($item['account_number'], $item['transaction_date'], $item['amount'], $item['description']);
            $tableCounts[$key] = isset($tableCounts[$key]) ? $tableCounts[$key] + 1 : 1;
        }
    }

    $keys = array_map('trim', (array) array_shift($rows));
    foreach ($rows as $row) {
        $csvItem = array();
        foreach ($row as $index => $value) {
            $csvItem[$keys[$index]] = $value;
        }
        if (!in_array($csvItem['Account Number'], $oldAccounts, true)) {
            continue;
        }
        $key = disposable_cross_card_key(
            $csvItem['Account Number'],
            $csvItem['Date'],
            $csvItem['Amount'],
            disposable_clean_description($csvItem['Description'])
        );
        $fileCounts[$key] = isset($fileCounts[$key]) ? $fileCounts[$key] + 1 : 1;
    }

    foreach ($fileCounts as $key => $count) {
        $tableCounts[$key] = isset($tableCounts[$key]) ? max($tableCounts[$key], $count) : $count;
    }
    return $tableCounts;
}

function disposable_import_csv_from_path($db_conn, $destinationPath) {
    $sql = 'SELECT id FROM dt_transaction_category WHERE title = ?';
    $stmt_sel_trans_cat = $db_conn->prepare($sql);

    $sql = 'INSERT INTO dt_transaction_category (title) VALUES (?)';
    $stmt_ins_trans_cat = $db_conn->prepare($sql);

    $sql = "SELECT COUNT(*) FROM dt_transaction WHERE 1
            AND COALESCE(account_number, '') = ?
            AND transaction_date = ?
            AND amount = ?
            AND `description` = ? ";
    $stmt_count_transaction = $db_conn->prepare($sql);

    $sql = 'INSERT INTO dt_transaction
        (transaction_date, account_type, account_name, account_number, institution_name, `name`, amount,
            `description`, transaction_category_id, is_covered, paycheck_date) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?)';
    $stmt_ins_transaction = $db_conn->prepare($sql);

    $rows = disposable_read_csv_rows($destinationPath);
    $imported = 0;
    $skipped = 0;
    $keys = array();
    $seen = array();
    $replacedCounts = disposable_count_replaced_card_transactions($db_conn, $rows);
    $replacedAccounts = disposable_replaced_accounts();
    $i = 0;

    foreach ($rows as $row) {
        if ($i == 0) {
            $keys = $row;
            $i++;
            continue;
        }

        $csvItem = array();
        foreach ($row as $index => $value) {
            $field = trim($keys[$index]);
            $csvItem[$field] = $value;
        }

        $desc = disposable_clean_description($csvItem['Description']);

        $data = array(
            'transaction_date' => $csvItem['Date'],
            'account_type' => $csvItem['Account Type'],
            'account_name' => $csvItem['Account Name'],
            'account_number' => $csvItem['Account Number'],
            'institution_name' => $csvItem['Institution Name'],
            'name' => trim(str_replace('$', '', $csvItem['Name'])),
            'amount' => $csvItem['Amount'],
            'description' => $desc,
        );

        $transactionDay = intval(date('d', strtotime($csvItem['Date'])));
        if ($transactionDay < 15) {
            $data['paycheck_date'] = date('Y-m-01', strtotime($csvItem['Date']));
        } else {
            $data['paycheck_date'] = date('Y-m-15', strtotime($csvItem['Date']));
        }

        $stmt_sel_trans_cat->execute(array($csvItem['Category']));
        $category = $stmt_sel_trans_cat->fetch(PDO::FETCH_ASSOC);

        if ($category) {
            $transactionCategoryId = $category['id'];
        } else {
            $stmt_ins_trans_cat->execute(array($csvItem['Category']));
            $transactionCategoryId = $db_conn->lastInsertId();
        }
        $data['transaction_category_id'] = $transactionCategoryId;

        // The same purchase can legitimately appear more than once, so the Nth copy
        // in the file is a duplicate only if the table already holds N copies.
        $accountNumber = $data['account_number'];
        $seenKey = disposable_transaction_key($accountNumber, $data['transaction_date'], $data['amount'], $desc);
        $seen[$seenKey] = isset($seen[$seenKey]) ? $seen[$seenKey] + 1 : 1;

        $stmt_count_transaction->execute(array($accountNumber, $data['transaction_date'], $data['amount'], $desc));
        $existing = (int) $stmt_count_transaction->fetchColumn();

        // Copies held by the card this one replaced count as existing too, whether
        // they are already in the table or anywhere in this file.
        if (isset($replacedAccounts[$accountNumber])) {
            $oldKey = disposable_cross_card_key($replacedAccounts[$accountNumber], $data['transaction_date'], $data['amount'], $desc);
            $existing += isset($replacedCounts[$oldKey]) ? $replacedCounts[$oldKey] : 0;
        }

        if ($existing >= $seen[$seenKey]) {
            $skipped++;
            $i++;
            continue;
        }

        $stmt_ins_transaction->execute(array(
            $data['transaction_date'],
            $data['account_type'],
            $data['account_name'],
            $data['account_number'],
            $data['institution_name'],
            $data['name'],
            $data['amount'],
            $data['description'],
            $data['transaction_category_id'],
            $data['paycheck_date'],
        ));
        $imported++;
        $i++;
    }

    return array('imported' => $imported, 'skipped' => $skipped);
}

function disposable_csv_with_paycheck_dates($destinationPath) {
    $rows = disposable_read_csv_rows($destinationPath);
    $output = fopen('php://temp', 'r+');
    $keys = array();
    $i = 0;

    foreach ($rows as $row) {
        if ($i == 0) {
            $keys = $row;
            $header = $keys;
            $header[] = 'Paycheck Date';
            fputcsv($output, $header);
            $i++;
            continue;
        }

        $csvItem = array();
        foreach ($row as $index => $value) {
            $field = trim($keys[$index]);
            $csvItem[$field] = $value;
        }

        $transactionDay = intval(date('d', strtotime($csvItem['Date'])));
        if ($transactionDay < 15) {
            $transactionDate = date('Y-m-01', strtotime($csvItem['Date']));
        } else {
            $transactionDate = date('Y-m-15', strtotime($csvItem['Date']));
        }

        $csvItem['Paycheck Date'] = $transactionDate;
        fputcsv($output, array_values($csvItem));
    }

    rewind($output);
    $csv = stream_get_contents($output);
    fclose($output);
    return $csv;
}
