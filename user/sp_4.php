<?php
	require_once 'db_mysql.php';
	
	$message = '';
	$messageType = '';
	$results = [];
	$executedSql = '';
	$paramValues = ['', '', '', '', '', ''];
	$affectedRows = 0;
	$verificationData = null;
	
	// Test IDs
	$TEST_TRAIN_ID = 9800;
	$TEST_PASSENGER_ID = 9801;
	$TEST_TRAIN_CAPACITY = 999;
	
	/**
	 * Get table column information
	 * @param mysqli $conn Database connection
	 * @param string $tableName Table name
	 * @return array ['columns' => [...], 'required' => [...], 'hasColumn' => ['colname' => bool]]
	 */
	function getTableColumns(mysqli $conn, string $tableName): array {
		$colStmt = $conn->query("SHOW COLUMNS FROM $tableName");
		$columns = [];
		$required = [];
		$hasColumn = [];
		
		while ($col = $colStmt->fetch_assoc()) {
			$fieldName = $col['Field'];
			$fieldLower = strtolower($fieldName);
			$isRequired = ($col['Null'] === 'NO' && $col['Default'] === null && strpos(strtolower($col['Extra'] ?? ''), 'auto_increment') === false);
			
			$columns[] = [
				'name' => $fieldName,
				'lower' => $fieldLower,
				'type' => $col['Type'],
				'null' => $col['Null'],
				'default' => $col['Default'],
				'extra' => $col['Extra'] ?? '',
				'required' => $isRequired
			];
			
			$hasColumn[$fieldLower] = true;
			
			if ($isRequired) {
				$required[] = $fieldName;
			}
		}
		
		return ['columns' => $columns, 'required' => $required, 'hasColumn' => $hasColumn];
	}
	
	/**
	 * Ensure test train exists with large capacity (to avoid Trigger 1)
	 * @param mysqli $conn Database connection
	 * @return void
	 */
	function ensureTestTrain(mysqli $conn): void {
		global $TEST_TRAIN_ID, $TEST_TRAIN_CAPACITY;
		
		$stmt = $conn->prepare("SELECT train_id FROM train WHERE train_id = ?");
		$stmt->bind_param("i", $TEST_TRAIN_ID);
		$stmt->execute();
		$exists = $stmt->get_result()->fetch_assoc();
		$stmt->close();
		
		if (!$exists) {
			$tableInfo = getTableColumns($conn, 'train');
			$hasColumn = $tableInfo['hasColumn'];
			$required = $tableInfo['required'];
			
			$insertCols = ['train_id'];
			$insertVals = [$TEST_TRAIN_ID];
			$bindTypes = 'i';
			
			// Add capacity
			if ($hasColumn['capacity'] ?? false) {
				$insertCols[] = 'capacity';
				$insertVals[] = $TEST_TRAIN_CAPACITY;
				$bindTypes .= 'i';
			}
			
			// Add other required columns with defaults
			foreach ($required as $reqCol) {
				$reqColLower = strtolower($reqCol);
				if (in_array($reqColLower, ['train_id', 'capacity'])) {
					continue;
				}
				
				if (!in_array($reqCol, $insertCols)) {
					$insertCols[] = $reqCol;
					if (strpos($reqColLower, 'name') !== false || strpos($reqColLower, 'model') !== false) {
						$insertVals[] = "Test Train $TEST_TRAIN_ID";
						$bindTypes .= 's';
					} else {
						$insertVals[] = 0;
						$bindTypes .= 'i';
					}
				}
			}
			
			$placeholders = str_repeat('?,', count($insertCols) - 1) . '?';
			$sql = "INSERT INTO train (" . implode(', ', $insertCols) . ") VALUES ($placeholders)";
			$insertStmt = $conn->prepare($sql);
			
			$refs = [];
			$refs[] = &$bindTypes;
			foreach ($insertVals as $key => $val) {
				$refs[] = &$insertVals[$key];
			}
			call_user_func_array([$insertStmt, 'bind_param'], $refs);
			
			$insertStmt->execute();
			$insertStmt->close();
		} else {
			// Update capacity if needed
			if (getTableColumns($conn, 'train')['hasColumn']['capacity'] ?? false) {
				$updateStmt = $conn->prepare("UPDATE train SET capacity = ? WHERE train_id = ?");
				$updateStmt->bind_param("ii", $TEST_TRAIN_CAPACITY, $TEST_TRAIN_ID);
				$updateStmt->execute();
				$updateStmt->close();
			}
		}
	}
	
	/**
	 * Ensure test passenger exists
	 * @param mysqli $conn Database connection
	 * @return void
	 */
	function ensureTestPassenger(mysqli $conn): void {
		global $TEST_PASSENGER_ID;
		
		$stmt = $conn->prepare("SELECT passenger_id FROM passenger WHERE passenger_id = ?");
		$stmt->bind_param("i", $TEST_PASSENGER_ID);
		$stmt->execute();
		$exists = $stmt->get_result()->fetch_assoc();
		$stmt->close();
		
		if (!$exists) {
			$tableInfo = getTableColumns($conn, 'passenger');
			$hasColumn = $tableInfo['hasColumn'];
			$required = $tableInfo['required'];
			
			$insertCols = ['passenger_id'];
			$insertVals = [$TEST_PASSENGER_ID];
			$bindTypes = 'i';
			
			// Add name column if it exists
			if ($hasColumn['name'] ?? false) {
				$insertCols[] = 'name';
				$insertVals[] = "Test Passenger $TEST_PASSENGER_ID";
				$bindTypes .= 's';
			} elseif ($hasColumn['passenger_name'] ?? false) {
				$insertCols[] = 'passenger_name';
				$insertVals[] = "Test Passenger $TEST_PASSENGER_ID";
				$bindTypes .= 's';
			}
			
			// Add other required columns with defaults
			foreach ($required as $reqCol) {
				$reqColLower = strtolower($reqCol);
				if ($reqColLower === 'passenger_id' || 
				    ($hasColumn['name'] ?? false && $reqColLower === 'name') ||
				    ($hasColumn['passenger_name'] ?? false && $reqColLower === 'passenger_name')) {
					continue;
				}
				
				if (!in_array($reqCol, $insertCols)) {
					$insertCols[] = $reqCol;
					if (strpos($reqColLower, 'name') !== false) {
						$insertVals[] = "Test $reqCol";
						$bindTypes .= 's';
					} else {
						$insertVals[] = 0;
						$bindTypes .= 'i';
					}
				}
			}
			
			$placeholders = str_repeat('?,', count($insertCols) - 1) . '?';
			$sql = "INSERT INTO passenger (" . implode(', ', $insertCols) . ") VALUES ($placeholders)";
			$insertStmt = $conn->prepare($sql);
			
			$refs = [];
			$refs[] = &$bindTypes;
			foreach ($insertVals as $key => $val) {
				$refs[] = &$insertVals[$key];
			}
			call_user_func_array([$insertStmt, 'bind_param'], $refs);
			
			$insertStmt->execute();
			$insertStmt->close();
		}
	}
	
	// Setup test data
	ensureTestTrain($conn);
	ensureTestPassenger($conn);
	
	// Handle POST requests
	if ($_SERVER['REQUEST_METHOD'] == 'POST') {
		if (isset($_POST['call_procedure'])) {
			$paramValues[0] = isset($_POST['param1']) ? trim($_POST['param1']) : '';
			$paramValues[1] = isset($_POST['param2']) ? trim($_POST['param2']) : '';
			$paramValues[2] = isset($_POST['param3']) ? trim($_POST['param3']) : '';
			$paramValues[3] = isset($_POST['param4']) ? trim($_POST['param4']) : '';
			$paramValues[4] = isset($_POST['param5']) ? trim($_POST['param5']) : '';
			$paramValues[5] = isset($_POST['param6']) ? trim($_POST['param6']) : '';
			
			// Validate required parameters
			if (empty($paramValues[0]) || empty($paramValues[1]) || empty($paramValues[2]) || 
			    empty($paramValues[3]) || empty($paramValues[4]) || empty($paramValues[5])) {
				$message = "Please enter all 6 parameter values";
				$messageType = "error";
			} else {
				$ticketId = (int)$paramValues[0];
				$passengerId = (int)$paramValues[1];
				$trainId = (int)$paramValues[2];
				$seatNum = $paramValues[3];
				$class = strtoupper(trim($paramValues[4]));
				$price = (float)$paramValues[5];
				
				$executedSql = "CALL sp_sell_ticket($ticketId, $passengerId, $trainId, '$seatNum', '$class', $price)";
				
				try {
					$stmt = $conn->prepare("CALL sp_sell_ticket(?, ?, ?, ?, ?, ?)");
					$stmt->bind_param("iiissd", $ticketId, $passengerId, $trainId, $seatNum, $class, $price);
					$stmt->execute();
					
					// Get affected rows (if available)
					$affectedRows = $stmt->affected_rows;
					
					// Check if procedure returns result sets
					$result = $stmt->get_result();
					if ($result) {
						$results['procedure'] = [];
						while ($row = $result->fetch_assoc()) {
							$results['procedure'][] = $row;
						}
					}
					
					// Move to next result set if any
					while ($stmt->next_result()) {
						$result = $stmt->get_result();
						if ($result) {
							while ($row = $result->fetch_assoc()) {
								if (!isset($results['procedure'])) {
									$results['procedure'] = [];
								}
								$results['procedure'][] = $row;
							}
						}
					}
					
					$stmt->close();
					
					// Verification SELECT - get inserted ticket (dynamically build column list)
					$tableInfo = getTableColumns($conn, 'ticket');
					$hasColumn = $tableInfo['hasColumn'];
					$verifyCols = ['ticket_id', 'passenger_id', 'train_id'];
					
					// Add optional columns if they exist
					if ($hasColumn['seat_num'] ?? false) {
						$verifyCols[] = 'seat_num';
					}
					if ($hasColumn['class'] ?? false) {
						$verifyCols[] = 'class';
					}
					if ($hasColumn['price'] ?? false) {
						$verifyCols[] = 'price';
					}
					if ($hasColumn['status'] ?? false) {
						$verifyCols[] = 'status';
					}
					
					$verifySql = "SELECT " . implode(', ', $verifyCols) . " FROM ticket WHERE ticket_id = ?";
					$verifyStmt = $conn->prepare($verifySql);
					$verifyStmt->bind_param("i", $ticketId);
					$verifyStmt->execute();
					$verifyResult = $verifyStmt->get_result();
					$verificationData = $verifyResult->fetch_assoc();
					$verifyStmt->close();
					
					$message = "Stored procedure executed successfully!";
					$messageType = "success";
				} catch (mysqli_sql_exception $e) {
					$errorMsg = $e->getMessage();
					
					// Still try to get verification data
					try {
						$tableInfo = getTableColumns($conn, 'ticket');
						$hasColumn = $tableInfo['hasColumn'];
						$verifyCols = ['ticket_id', 'passenger_id', 'train_id'];
						
						if ($hasColumn['seat_num'] ?? false) {
							$verifyCols[] = 'seat_num';
						}
						if ($hasColumn['class'] ?? false) {
							$verifyCols[] = 'class';
						}
						if ($hasColumn['price'] ?? false) {
							$verifyCols[] = 'price';
						}
						if ($hasColumn['status'] ?? false) {
							$verifyCols[] = 'status';
						}
						
						$verifySql = "SELECT " . implode(', ', $verifyCols) . " FROM ticket WHERE ticket_id = ?";
						$verifyStmt = $conn->prepare($verifySql);
						$verifyStmt->bind_param("i", $ticketId);
						$verifyStmt->execute();
						$verifyResult = $verifyStmt->get_result();
						$verificationData = $verifyResult->fetch_assoc();
						$verifyStmt->close();
					} catch (Exception $e2) {
						// Ignore verification error
					}
					
					$message = "Error: " . $errorMsg;
					$messageType = "error";
				} catch (Exception $e) {
					$message = "Error: " . $e->getMessage();
					$messageType = "error";
				}
			}
		}
	}
?>
<!DOCTYPE html>
<html>
<head>
	<title>Stored Procedure 4</title>
	<style>
		body {
			font-family: Arial, sans-serif;
			max-width: 900px;
			margin: 50px auto;
			padding: 20px;
			background-color: white;
		}
		h1 {
			text-align: center;
			font-weight: bold;
			margin-bottom: 30px;
		}
		.form-group {
			margin-bottom: 15px;
		}
		label {
			display: block;
			margin-bottom: 5px;
			font-weight: bold;
		}
		input[type="text"], input[type="number"], select {
			width: 100%;
			padding: 8px;
			border: 1px solid #ccc;
			border-radius: 4px;
			box-sizing: border-box;
		}
		button {
			padding: 10px 20px;
			margin: 10px 10px 10px 0;
			font-size: 16px;
			cursor: pointer;
			border: none;
			border-radius: 5px;
		}
		.btn-call {
			background-color: #007bff;
			color: white;
		}
		.btn-call:hover {
			background-color: #0056b3;
		}
		.btn-back {
			background-color: #6c757d;
			color: white;
		}
		.btn-back:hover {
			background-color: #5a6268;
		}
		.message {
			padding: 15px;
			margin: 20px 0;
			border-radius: 5px;
			white-space: pre-wrap;
		}
		.success {
			background-color: #d4edda;
			color: #155724;
			border: 1px solid #c3e6cb;
		}
		.error {
			background-color: #f8d7da;
			color: #721c24;
			border: 1px solid #f5c6cb;
		}
		.results {
			margin-top: 30px;
		}
		.result-set {
			margin-bottom: 30px;
		}
		.result-set h3 {
			margin-bottom: 10px;
			color: #007bff;
		}
		.result-set p {
			margin-bottom: 10px;
			color: #666;
		}
		table {
			width: 100%;
			border-collapse: collapse;
			margin-top: 10px;
		}
		table th, table td {
			border: 1px solid #ddd;
			padding: 8px;
			text-align: left;
		}
		table th {
			background-color: #f8f9fa;
			font-weight: bold;
		}
		table tr:nth-child(even) {
			background-color: #f8f9fa;
		}
		.empty-result {
			color: #999;
			font-style: italic;
		}
		.sql-info {
			background-color: #e9ecef;
			padding: 10px;
			border-radius: 4px;
			margin-bottom: 20px;
			font-family: monospace;
		}
		.info-box {
			background-color: #e9ecef;
			padding: 10px;
			border-radius: 4px;
			margin-bottom: 20px;
		}
		.hint {
			font-size: 12px;
			color: #666;
			font-style: italic;
			margin-top: 3px;
		}
	</style>
</head>
<body>
	<h1>Stored Procedure 4</h1>
	
	<form method="POST" action="">
		<div class="form-group">
			<label for="param1">Parameter 1 (p_ticket_id):</label>
			<input type="number" id="param1" name="param1" value="<?php echo htmlspecialchars($paramValues[0]); ?>" placeholder="Enter ticket_id (e.g., 9801)" min="1" required>
		</div>
		
		<div class="form-group">
			<label for="param2">Parameter 2 (p_passenger_id):</label>
			<input type="number" id="param2" name="param2" value="<?php echo htmlspecialchars($paramValues[1]); ?>" placeholder="Enter passenger_id (e.g., 9801)" min="1" required>
		</div>
		
		<div class="form-group">
			<label for="param3">Parameter 3 (p_train_id):</label>
			<input type="number" id="param3" name="param3" value="<?php echo htmlspecialchars($paramValues[2]); ?>" placeholder="Enter train_id (e.g., 9800)" min="1" required>
		</div>
		
		<div class="form-group">
			<label for="param4">Parameter 4 (p_seat_num):</label>
			<input type="text" id="param4" name="param4" value="<?php echo htmlspecialchars($paramValues[3]); ?>" placeholder="Enter seat number (e.g., A12)" maxlength="20" required>
		</div>
		
		<div class="form-group">
			<label for="param5">Parameter 5 (p_class):</label>
			<select id="param5" name="param5" required>
				<option value="">-- Select Class --</option>
				<option value="ECONOMY" <?php echo ($paramValues[4] === 'ECONOMY') ? 'selected' : ''; ?>>ECONOMY</option>
				<option value="BUSINESS" <?php echo ($paramValues[4] === 'BUSINESS') ? 'selected' : ''; ?>>BUSINESS</option>
				<option value="FIRST" <?php echo ($paramValues[4] === 'FIRST') ? 'selected' : ''; ?>>FIRST</option>
			</select>
			<div class="hint">Must be one of: ECONOMY, BUSINESS, or FIRST</div>
		</div>
		
		<div class="form-group">
			<label for="param6">Parameter 6 (p_price):</label>
			<input type="number" id="param6" name="param6" value="<?php echo htmlspecialchars($paramValues[5]); ?>" placeholder="Enter price (e.g., 150.00)" step="0.01" min="0" required>
		</div>
		
		<button type="submit" name="call_procedure" class="btn-call">Call Stored Procedure</button>
	</form>
	
	<a href="index.php" class="btn-back" style="display: inline-block; text-decoration: none; margin-top: 10px;">← Back to Home</a>
	
	<?php if ($message): ?>
		<div class="message <?php echo $messageType; ?>">
			<?php echo htmlspecialchars($message); ?>
		</div>
	<?php endif; ?>
	
	<?php if ($executedSql): ?>
		<div class="sql-info">
			<strong>Executed SQL:</strong> <?php echo htmlspecialchars($executedSql); ?>
		</div>
		<?php if ($affectedRows !== null): ?>
			<div class="info-box">
				<strong>Affected Rows:</strong> <?php echo $affectedRows; ?>
			</div>
		<?php endif; ?>
	<?php endif; ?>
	
	<?php if (!empty($results)): ?>
		<div class="results">
			<!-- Procedure Result Sets (if any) -->
			<?php if (isset($results['procedure']) && !empty($results['procedure'])): ?>
				<div class="result-set">
					<h3>Procedure Result Set</h3>
					<p>Rows: <?php echo count($results['procedure']); ?></p>
					<table>
						<thead>
							<tr>
								<?php foreach (array_keys($results['procedure'][0]) as $col): ?>
									<th><?php echo htmlspecialchars($col); ?></th>
								<?php endforeach; ?>
							</tr>
						</thead>
						<tbody>
							<?php foreach ($results['procedure'] as $row): ?>
								<tr>
									<?php foreach ($row as $value): ?>
										<td><?php echo htmlspecialchars($value ?? 'NULL'); ?></td>
									<?php endforeach; ?>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			<?php endif; ?>
		</div>
	<?php endif; ?>
	
	<?php if ($verificationData !== null): ?>
		<div class="results">
			<div class="result-set">
				<h3>Verification: Inserted Ticket</h3>
				<table>
					<thead>
						<tr>
							<?php foreach (array_keys($verificationData) as $col): ?>
								<th><?php echo htmlspecialchars($col); ?></th>
							<?php endforeach; ?>
						</tr>
					</thead>
					<tbody>
						<tr>
							<?php foreach ($verificationData as $value): ?>
								<td><?php echo htmlspecialchars($value ?? 'NULL'); ?></td>
							<?php endforeach; ?>
						</tr>
					</tbody>
				</table>
			</div>
		</div>
	<?php elseif ($executedSql && $messageType === 'success' && $verificationData === null): ?>
		<div class="results">
			<div class="result-set">
				<h3>Verification: Inserted Ticket</h3>
				<p class="empty-result">Ticket not found (may have been inserted with different ticket_id or procedure failed silently).</p>
			</div>
		</div>
	<?php endif; ?>
</body>
</html>
