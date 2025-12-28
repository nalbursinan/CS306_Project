<?php
	require_once 'db_mysql.php';
	
	$message = '';
	$messageType = '';
	$results = [];
	$executedSql = '';
	$paramValue = '';
	$affectedRows = 0;
	$verificationData = null;
	
	// Test ticket IDs
	$TEST_TICKET_ID_1 = 9701;  // ACTIVE - should cancel successfully
	$TEST_TICKET_ID_2 = 9702;  // Already CANCELLED
	$TEST_TICKET_ID_3 = 99999; // Non-existent
	$TEST_TRAIN_ID = 9700;
	$TEST_PASSENGER_ID = 9701;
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
			$insertStmt = $conn->prepare("INSERT INTO train (train_id, capacity) VALUES (?, ?)");
			$insertStmt->bind_param("ii", $TEST_TRAIN_ID, $TEST_TRAIN_CAPACITY);
			$insertStmt->execute();
			$insertStmt->close();
		} else {
			$updateStmt = $conn->prepare("UPDATE train SET capacity = ? WHERE train_id = ?");
			$updateStmt->bind_param("ii", $TEST_TRAIN_CAPACITY, $TEST_TRAIN_ID);
			$updateStmt->execute();
			$updateStmt->close();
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
	
	/**
	 * Ensure test ticket exists with specified status
	 * @param mysqli $conn Database connection
	 * @param int $ticketId Ticket ID
	 * @param string $status Ticket status
	 * @return void
	 */
	function ensureTestTicket(mysqli $conn, int $ticketId, string $status): void {
		global $TEST_TRAIN_ID, $TEST_PASSENGER_ID;
		
		// Check if ticket exists
		$stmt = $conn->prepare("SELECT ticket_id FROM ticket WHERE ticket_id = ?");
		$stmt->bind_param("i", $ticketId);
		$stmt->execute();
		$exists = $stmt->get_result()->fetch_assoc();
		$stmt->close();
		
		if (!$exists) {
			$tableInfo = getTableColumns($conn, 'ticket');
			$hasColumn = $tableInfo['hasColumn'];
			$required = $tableInfo['required'];
			$isAutoIncrement = false;
			
			// Check if ticket_id is AUTO_INCREMENT
			foreach ($tableInfo['columns'] as $col) {
				if (strtolower($col['name']) === 'ticket_id' && strpos(strtolower($col['extra']), 'auto_increment') !== false) {
					$isAutoIncrement = true;
					break;
				}
			}
			
			// Build INSERT statement
			$insertCols = [];
			$insertVals = [];
			$bindTypes = '';
			
			if (!$isAutoIncrement) {
				$insertCols[] = 'ticket_id';
				$insertVals[] = $ticketId;
				$bindTypes .= 'i';
			}
			
			// Add train_id
			if ($hasColumn['train_id'] ?? false) {
				$insertCols[] = 'train_id';
				$insertVals[] = $TEST_TRAIN_ID;
				$bindTypes .= 'i';
			}
			
			// Add passenger_id
			if ($hasColumn['passenger_id'] ?? false) {
				$insertCols[] = 'passenger_id';
				$insertVals[] = $TEST_PASSENGER_ID;
				$bindTypes .= 'i';
			}
			
			// Add status
			if ($hasColumn['status'] ?? false) {
				$insertCols[] = 'status';
				$insertVals[] = $status;
				$bindTypes .= 's';
			}
			
			// Add other required columns with defaults
			foreach ($required as $reqCol) {
				$reqColLower = strtolower($reqCol);
				if (in_array($reqColLower, ['ticket_id', 'train_id', 'passenger_id', 'status'])) {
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
			$sql = "INSERT INTO ticket (" . implode(', ', $insertCols) . ") VALUES ($placeholders)";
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
			// Update existing ticket status if needed
			$stmt = $conn->prepare("SELECT status FROM ticket WHERE ticket_id = ?");
			$stmt->bind_param("i", $ticketId);
			$stmt->execute();
			$result = $stmt->get_result();
			$row = $result->fetch_assoc();
			$stmt->close();
			
			if ($row && $row['status'] !== $status) {
				$updateStmt = $conn->prepare("UPDATE ticket SET status = ? WHERE ticket_id = ?");
				$updateStmt->bind_param("si", $status, $ticketId);
				$updateStmt->execute();
				$updateStmt->close();
			}
		}
	}
	
	// Setup test data
	ensureTestTrain($conn);
	ensureTestPassenger($conn);
	ensureTestTicket($conn, $TEST_TICKET_ID_1, 'ACTIVE');
	ensureTestTicket($conn, $TEST_TICKET_ID_2, 'CANCELLED');
	
	// Handle POST requests
	if ($_SERVER['REQUEST_METHOD'] == 'POST') {
		if (isset($_POST['call_procedure'])) {
			$paramValue = isset($_POST['param1']) ? trim($_POST['param1']) : '';
			
			if (empty($paramValue)) {
				$message = "Please enter a ticket_id value";
				$messageType = "error";
			} else {
				$ticketId = (int)$paramValue;
				$executedSql = "CALL sp_cancel_ticket($ticketId)";
				
				try {
					$stmt = $conn->prepare("CALL sp_cancel_ticket(?)");
					$stmt->bind_param("i", $ticketId);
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
					
					// Verification SELECT - get final ticket status
					$verifyStmt = $conn->prepare("SELECT ticket_id, status, train_id, passenger_id FROM ticket WHERE ticket_id = ?");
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
						$verifyStmt = $conn->prepare("SELECT ticket_id, status, train_id, passenger_id FROM ticket WHERE ticket_id = ?");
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
	<title>Stored Procedure 3</title>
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
		input[type="text"], input[type="number"] {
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
	</style>
</head>
<body>
	<h1>Stored Procedure 3</h1>
	
	<div class="form-group">
		<label for="param1">Parameter 1:</label>
		<input type="number" id="param1" name="param1" value="<?php echo htmlspecialchars($paramValue); ?>" placeholder="Enter ticket_id (e.g., 9701, 9702, 99999)">
	</div>
	
	<form method="POST" action="">
		<input type="hidden" name="param1" id="param1_hidden" value="">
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
				<h3>Verification: Final Ticket Status</h3>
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
	<?php elseif ($executedSql && $verificationData === null): ?>
		<div class="results">
			<div class="result-set">
				<h3>Verification: Final Ticket Status</h3>
				<p class="empty-result">Ticket not found (ticket_id does not exist or was deleted).</p>
			</div>
		</div>
	<?php endif; ?>
	
	<script>
		// Sync visible input with hidden input on form submit
		document.querySelector('form').addEventListener('submit', function(e) {
			var visibleInput = document.getElementById('param1');
			var hiddenInput = document.getElementById('param1_hidden');
			hiddenInput.value = visibleInput.value;
		});
	</script>
</body>
</html>
