<?php
class Bills {
	
	public $numReps = 300;
	public $today = "";
	public $nextPayDay;
	public $sthInsertDate;
	public $sthCheckDate;
	public $user_id;
	public $bill_id;
	
	public function __construct($numReps = 50) {
		$this->numReps = $numReps;
	}
	public function setPayPeriod($nextPayDay="", $today="") {	
		if ($today == "") {
			$today = date("Y-m-d H:i:s");
		}
		$end_date = "";
		$start_date = $today;
		$start_day = intval(date("d", strtotime($start_date)));
		
		if ($start_day < 15) {
			
			$nextPayDay = date("Y-m-14", strtotime($start_date));
		} else {
			
			$d = new DateTime($start_date); 
			$nextPayDay = $d->format( 'Y-m-t' );
		}
		$this->today = $today;
		$this->nextPayDay = $nextPayDay;	
	}
	public function deleteOldDates() {
		global $db_conn;
		
		$query = "
		truncate vnd_bill_dates ";
		
		$data = array();
		//$data['dateNow'] = date("Y-m-d H:i:s");
		
		$sth = $db_conn->prepare($query);
		$sth->execute($data);

		$sql = "DELETE FROM vnd_bills WHERE vnd_frequency = 'Once' AND DATE_SUB(NOW(), INTERVAL 2 DAY) > DATE(vnd_frequency_value) ";
		execQuery($sql, []);
	}
	
	public function loadBillsByUserID($user_id) {
		global $db_conn;
		
		$query = "
		SELECT * FROM vnd_bills 
		WHERE vnd_user_id = :user_id 
		ORDER BY vnd_frequency, vnd_frequency_type ";
		
		$data = array();
		$data['user_id'] = $user_id;
		
		$sth = $db_conn->prepare($query);
		$sth->execute($data);
		$resultset = $sth->fetchAll();
		$resultset = cleanRS($resultset);
		return $resultset;	
	}
	
	public function loadBillDatesByUserID($user_id, $pay_period_id = 0, $paycheck_date = "") {
		global $db_conn;
		
		// (bill_id, paycheck_date) isn't unique in the passed table, so join only its lowest id to keep one row per bill date.
		$query = "
		SELECT 
		bd.vnd_id,
		bd.bill_id,
		vnd_bill_desc,
		vnd_amount,
		vnd_date,
		vnd_user_id,
		vnd_is_auto,
		vnd_is_future,
		is_heavy,
		vnd_frequency,
		vnd_frequency_type,
		can_be_multiplied_by,
		CASE WHEN pb.is_enabled iS NULL THEN 
			1 
		ELSE 
			pb.is_enabled 
		END as is_enabled, 
		
		CASE WHEN pb.multiplier iS NULL THEN
		    1 
		ELSE 
		    pb.multiplier
		END as multiplier
		FROM vnd_bill_dates bd
		LEFT JOIN (
			SELECT bill_id, MIN(id) AS id
			FROM vnd_pay_period_bill_date_passed
			WHERE paycheck_date = :paycheck_date
			GROUP BY bill_id
		) first_pb ON bd.bill_id = first_pb.bill_id
		LEFT JOIN vnd_pay_period_bill_date_passed pb ON pb.id = first_pb.id
		WHERE 1
		AND bd.vnd_user_id = :user_id
		and bd.vnd_date between :start_date and :end_date
		ORDER BY bd.vnd_date, bd.vnd_bill_desc, bd.vnd_id ";

		
		
		$data = array();
		$data['user_id'] = $user_id;
		$data['start_date'] = $this->today;
		$data['end_date'] = $this->nextPayDay;
		$data['paycheck_date'] = $paycheck_date;

		$sth = $db_conn->prepare($query);
		$sth->execute($data);
		$resultset = $sth->fetchAll();
		$resultset = cleanRS($resultset);
		return $resultset;	
	}
	
	public function generateBillDatesByUserID($user_id) {
		global $db_conn;
		
		$this->user_id = $user_id;
		
		$queryInsertDate = "INSERT INTO vnd_bill_dates 
		(vnd_bill_desc,  vnd_user_id,  vnd_amount,  vnd_date,  vnd_is_future,   is_heavy,  vnd_frequency,  
		 	 vnd_frequency_type,  bill_id) VALUES
		(:vnd_bill_desc, :vnd_user_id, :vnd_amount, :vnd_date, :vnd_is_future, :is_heavy, :vnd_frequency,
		 	:vnd_frequency_type, :bill_id) ";
		$this->sthInsertDate = $db_conn->prepare($queryInsertDate);
		
		$queryCheckDate = "
		SELECT vnd_id FROM vnd_bill_dates 
		WHERE vnd_bill_desc = :vnd_bill_desc 
		and vnd_date = :vnd_date and vnd_user_id = :user_id LIMIT 1 ";
		$this->sthCheckDate = $db_conn->prepare($queryCheckDate);


		$resultset = $this->loadBillsByUserID($user_id);
		foreach ($resultset as $getItem) {
			$this->bill_id = $getItem['vnd_id'];

			switch ($getItem['vnd_frequency']) {
				case "Once":

						$this->loadOnce($getItem['vnd_frequency_value'], $getItem['vnd_bill'], $getItem['amount'], $getItem['vnd_frequency_type'], $getItem['is_future'], $getItem['is_heavy'], $getItem['vnd_frequency'], $getItem['vnd_frequency_type']);
					break;
				case "Once Per Month":
					$this->loadOncePerMonth($getItem['vnd_frequency_value'], $getItem['vnd_bill'], $getItem['amount'], $getItem['vnd_frequency_type'],
						$getItem['is_future'], $getItem['is_heavy'], $getItem['vnd_frequency'], $getItem['vnd_frequency_type'], $getItem['end_date'], $getItem['start_date']);
					break;
				case "Every 3 Months":
					$this->loadEveryXMonths($getItem['vnd_frequency_value'], $getItem['vnd_bill'], $getItem['amount'], $getItem['vnd_frequency_type'], 3, $getItem['is_future'], $getItem['is_heavy'], $getItem['vnd_frequency'], $getItem['vnd_frequency_type']);
					break;
				case "Every 1 Month":
					$this->loadEveryXMonths($getItem['vnd_frequency_value'], $getItem['vnd_bill'], $getItem['amount'], $getItem['vnd_frequency_type'], 1, $getItem['is_future'], $getItem['is_heavy'], $getItem['vnd_frequency'], $getItem['vnd_frequency_type']);
					break;
				case "Once Per Week":
					$this->loadOncePerWeek($getItem['vnd_frequency_value'], $getItem['vnd_bill'], $getItem['amount'], $getItem['vnd_frequency_type'], $getItem['is_future'], $getItem['is_heavy'], $getItem['vnd_frequency'], $getItem['vnd_frequency_type']);
					break;
				case "Every 2 Weeks":
					$this->loadEveryXWeeks($getItem['vnd_frequency_value'], $getItem['vnd_bill'], $getItem['amount'], $getItem['vnd_frequency_type'], 2, $getItem['is_future'], $getItem['is_heavy'], $getItem['vnd_frequency'], $getItem['vnd_frequency_type']);
					break;
				case "Every 1 Week":
					$this->loadEveryXWeeks($getItem['vnd_frequency_value'], $getItem['vnd_bill'], $getItem['amount'], $getItem['vnd_frequency_type'], 1, $getItem['is_future'], $getItem['is_heavy'], $getItem['vnd_frequency'], $getItem['vnd_frequency_type']);
					break;
				case "Every 4 Weeks":
					$this->loadEveryXWeeks($getItem['vnd_frequency_value'], $getItem['vnd_bill'], $getItem['amount'], $getItem['vnd_frequency_type'], 4, $getItem['is_future'], $getItem['is_heavy'], $getItem['vnd_frequency'], $getItem['vnd_frequency_type']);
					break;
			}
		}
	}

	public function loadExpensesAppData() 
	{
		global $db_conn;

		$sql = "SELECT b.vnd_id 
        , b.vnd_bill as title 
        , b.vnd_frequency_value as day_of_month
        , b.amount
		, b.collapsed
		, b.index
        FROM vnd_bills b
        WHERE 1 
        AND b.vnd_frequency = 'Once Per Month'
        AND b.vnd_frequency_type = 'Day of Month'
        AND IFNULL(vnd_frequency_value, '') <> ''
        ORDER BY b.vnd_bill ASC ";

		$results = getQuery($sql);

		$sql = "UPDATE vnd_bills SET `index` = :index WHERE vnd_id = :id";
		$stmt_update_bill = $db_conn->prepare($sql);

		foreach ($results as $index => $item) {
			$id = $item['vnd_id'];
			
			$stmt_update_bill->execute([
				'index' => $index, 
				'id' => $id
			]);
		}

		$sql = "SELECT b.vnd_id 
        , b.vnd_bill as title 
        , b.vnd_frequency_value as day_of_month
        , b.amount
		, b.collapsed
		, b.index
        FROM vnd_bills b
        WHERE 1 
        AND b.vnd_frequency = 'Once Per Month'
        AND b.vnd_frequency_type = 'Day of Month'
        AND IFNULL(vnd_frequency_value, '') <> ''
        ORDER BY b.vnd_bill ASC ";

		$results = getQuery($sql);

		foreach ($results as $index => $item) {
			$results[$index]['amount'] = number_format($item['amount'], 2, '.', '');
			$longName = $item['title'];
			$shortName = substr($longName, 0, 15);
			$mediumName = substr($longName, 0, 21);
			$results[$index]['medium_title'] = $mediumName;
			$results[$index]['title'] = $shortName;
			$results[$index]['long_title'] = $longName;
		}

		return $results;
	}

	public function loadOncePerMonth($freq_value, $bill_desc, $amount, $freq_type="Day of Month", $is_future=0,
									 $is_heavy=0, $vnd_frequency, $vnd_frequency_type, $end_date=null, $start_date=null) {
		
		global $db_conn;
		
		if ($freq_type == "Day of Month") {
			$freq_value = intval($freq_value);
			$date2 = strtotime($this->today);
			$month = date("m", $date2);
			$year = date("Y", $date2);

			for ($i = 0; $i < $this->numReps; $i++) {
				if ($month < 10 && substr($month, 0, 1) != "0") {
					$month = "0" . (String)$month;
				}
				if ($freq_value < 10 && substr($freq_value, 0, 1) != "0") {
					$freq_value = "0" . (String)$freq_value;
				}

				if ($month == 02) {
					if ($freq_value > 28) {
						$freq_value = 28;
					}
				}

				if ($freq_value < 32) {

					$passesFutureValidation = false;
					if (!$end_date || $end_date == "0000-00-00") {
						$passesFutureValidation = true;
					} else {
						if (strtotime($year . "-" . $month . "-" . $freq_value) <= strtotime($end_date)) {
							$passesFutureValidation = true;
						}
					}

					//*/
					$passesPrevValidation = false;
					if (!$start_date || $start_date == "0000-00-00") {
						$passesPrevValidation = true;
					} else {
						if (strtotime($year . "-" . $month . "-" . $freq_value) >= strtotime($start_date)) {
							$passesPrevValidation = true;
						}
					}
					//*/

					if ($passesFutureValidation && $passesPrevValidation) {
						$data = array();
						$data['vnd_bill_desc'] = $bill_desc;
						$data['user_id'] = $this->user_id;
						$data['vnd_date'] = $year . "-" . $month . "-" . $freq_value;
						$this->sthCheckDate->execute($data);
						$HasDates = $this->sthCheckDate->fetchAll();
						if (count($HasDates) == 0) {
							$data = array();
							$data['vnd_bill_desc'] = $bill_desc;
							$data['vnd_user_id'] = $this->user_id;
							$data['vnd_amount'] = $amount;
							$data['vnd_date'] = $year . "-" . $month . "-" . $freq_value;
							$data['vnd_is_future'] = $is_future;
							$data['is_heavy'] = $is_heavy;
							$data['vnd_frequency'] = $vnd_frequency;
							$data['vnd_frequency_type'] = $vnd_frequency_type;
							$data['bill_id'] = $this->bill_id;
							$this->sthInsertDate->execute($data);
						}
					}
					$month = intval($month);
					if ($month < 12) {
						$month++;
					} else {
						$year++;
						$month = 1;
					}
				}
			}
		}
	}

	public function loadEveryXMonths($freq_value, $bill_desc, $amount, $freq_type="Day of Month", $numMonths=1,
									 $is_future=0, $is_heavy=0, $vnd_frequency,
									 $vnd_frequency_type) {

		global $db_conn;

		if ($freq_type == "Starting From") {
			$date2 = strtotime($this->today);
			$numDays = $numMonths * 30;
			$startDate = date('Y-m-d', strtotime($freq_value));
			$each_date = $startDate;
			if ($numMonths == 0) {
				$numMonths = 1;
			}
			for ($i = 0; $i < $this->numReps; $i++) {
				$use_date = date('Y-m-d', strtotime($each_date . " +" . $numDays . " days"));
				$data = array();
				$data['vnd_bill_desc'] = $bill_desc;
				$data['user_id'] = $this->user_id;
				$data['vnd_date'] = $use_date;
				$this->sthCheckDate->execute($data);
				$HasDates = $this->sthCheckDate->fetchAll();

				if (count($HasDates) == 0) {
					$data = array();
					$data['vnd_bill_desc'] = $bill_desc;
					$data['vnd_user_id'] = $this->user_id;
					$data['vnd_amount'] = $amount;
					$data['vnd_date'] = $use_date;
					$data['vnd_is_future'] = $is_future;
					$data['is_heavy'] = $is_heavy;
					$data['vnd_frequency'] = $vnd_frequency;
					$data['vnd_frequency_type'] = $vnd_frequency_type;
					$data['bill_id'] = $this->bill_id;
					$this->sthInsertDate->execute($data);
				}
				$each_date = $use_date;
			}
		}
	}

	public function loadOnce($freq_value, $bill_desc, $amount, $freq_type, $is_future=0, $is_heavy=0, $vnd_frequency,
							 $vnd_frequency_type) {
		global $db_conn;

		$data = array();
		$data['vnd_bill_desc'] = $bill_desc;
		$data['user_id'] = $this->user_id;
		$data['vnd_date'] = $freq_value;
		$this->sthCheckDate->execute($data);
		$HasDates = $this->sthCheckDate->fetchAll();
		if (count($HasDates) == 0) {
			$data = array();
			$data['vnd_bill_desc'] = $bill_desc;
			$data['vnd_user_id'] = $this->user_id;
			$data['vnd_amount'] = $amount;
			$data['vnd_date'] = $freq_value;
			$data['vnd_is_future'] = $is_future;
			$data['is_heavy'] = $is_heavy;
			$data['vnd_frequency'] = $vnd_frequency;
			$data['vnd_frequency_type'] = $vnd_frequency_type;
			$data['bill_id'] = $this->bill_id;
			$this->sthInsertDate->execute($data);
		}
	}

	public function loadOncePerWeek($freq_value, $bill_desc, $amount, $freq_type="Day of Week", $is_future=0,
									$is_heavy=0, $vnd_frequency,
									$vnd_frequency_type) {
		global $db_conn;
		if ($freq_type == "Day of Week") {
			$date2 = strtotime($this->today);
			$currentDay = date("w");
			$weekday_diff = $freq_value - $currentDay;
			if ($weekday_diff > 0) {  
				$startDate = date('d', strtotime($this->today . " +" . $weekday_diff . " days"));
			}
			else {
				$startDate = date('d', strtotime($this->today . " -" . $weekday_diff . " days"));
			}
			
			$year = date("Y", $date2);
			$month = date("m", $date2);
			$each_date = $year . "-" . $month . "-" . $startDate;
			for ($i = 0; $i < $this->numReps; $i++) {
				
				$use_date = date('Y-m-d', strtotime($each_date . " +" . "7 days"));
				$data = array();
				$data['vnd_bill_desc'] = $bill_desc;
				$data['user_id'] = $this->user_id;
				$data['vnd_date'] = $use_date;
				$this->sthCheckDate->execute($data);
				$HasDates = $this->sthCheckDate->fetchAll();

				if (count($HasDates) == 0) {
					$data = array();
					$data['vnd_bill_desc'] = $bill_desc;
					$data['vnd_user_id'] = $this->user_id;
					$data['vnd_amount'] = $amount;
					$data['vnd_date'] = $use_date;
					$data['vnd_is_future'] = $is_future;
					$data['is_heavy'] = $is_heavy;
					$data['vnd_frequency'] = $vnd_frequency;
					$data['vnd_frequency_type'] = $vnd_frequency_type;
					$data['bill_id'] = $this->bill_id;
					$this->sthInsertDate->execute($data);
				}
				$each_date = $use_date;
			}
		}
	}
	public function loadEveryXWeeks($freq_value, $bill_desc, $amount, $freq_type="Starting From", $numWeeks=2,
									$is_future=0, $is_heavy=0, $vnd_frequency,
									$vnd_frequency_type) {
	
		global $db_conn;
		
		if ($freq_type == "Starting From") {	
			$date2 = strtotime($this->today);
			$numDays = $numWeeks * 7;
			$startDate = date('Y-m-d', strtotime($freq_value));
			$each_date = $startDate;
			if ($numWeeks == 0) {
				$numWeeks = 1;
			}
			for ($i = 0; $i < $this->numReps; $i++) {
				$use_date = date('Y-m-d', strtotime($each_date . " +" . $numDays . " days"));
				$data = array();
				$data['vnd_bill_desc'] = $bill_desc;
				$data['user_id'] = $this->user_id;
				$data['vnd_date'] = $use_date;
				$this->sthCheckDate->execute($data);
				$HasDates = $this->sthCheckDate->fetchAll();

				if (count($HasDates) == 0) {
					$data = array();
					$data['vnd_bill_desc'] = $bill_desc;
					$data['vnd_user_id'] = $this->user_id;
					$data['vnd_amount'] = $amount;
					$data['vnd_date'] = $use_date;
					$data['vnd_is_future'] = $is_future;
					$data['is_heavy'] = $is_heavy;
					$data['vnd_frequency'] = $vnd_frequency;
					$data['vnd_frequency_type'] = $vnd_frequency_type;
					$data['bill_id'] = $this->bill_id;
					$this->sthInsertDate->execute($data);
				}
				$each_date = $use_date;
			}
		}
	}

	public function sendFutureCharges()
	{
		global $db_conn;

		$date_from = date("Y-m-d");
		$cur_day = intval(date("m"));
		if ($cur_day < 15) {
			$date_to = date("Y-m-t");
		} else {
			$date_to = date('Y-m-15 23:59:59', strtotime('next month'));
		}

		$email_content = "Hello, you have the following Appointments coming up in this paycheck, or the following: <br><br>";

		$sql = "SELECT bd.vnd_bill_desc, bd.vnd_date, bd.vnd_amount
				FROM vnd_bill_dates bd
				WHERE vnd_is_future = 1
				and vnd_date BETWEEN :date_from and :date_to ";

		$stmt = $db_conn->prepare($sql);

		$data = array(
			"date_from" => $date_from,
			"date_to" =>  $date_to
		);
		$stmt->execute($data);
		$resultset = $stmt->fetchAll(PDO::FETCH_ASSOC);
		if (count($resultset) > 0) {
			foreach ($resultset as $getItem) {

				$email_content .= "- " . $getItem['vnd_bill_desc'] . ", on " . date("m/d/Y", strtotime($getItem['vnd_date'])) . ", for the amount: $" . round($getItem['vnd_amount'], 2) . "<br>";
			}

			$headers = 'From: asimo124@yahoo.com' . "\r\n" .
				'X-Mailer: PHP/' . phpversion();
			$headers .= 'MIME-Version: 1.0' . "\r\n";
			$headers .= 'Content-type: text/html; charset=iso-8859-1';
			mail("ahawley@claimatic.com", "Appointments this Week", $email_content, $headers);
		}
	}

}
?>
