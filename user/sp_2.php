<?php
	require_once 'db_mysql.php';
	
	$message = '';
	$messageType = '';
	$results = [];
	$executedSql = '';
	$paramValue = '';
	
	// Test company IDs
	$TEST_COMPANY_ID_1 = 9600;  // With test data
	$TEST_COMPANY_ID_2 = 9601;  // Empty (no related data)
	$TEST_COMPANY_ID_3 = 99999; // Non-existent
	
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
	 * Ensure test company exists with test data
	 * @param mysqli $conn Database connection
	 * @param int $companyId Company ID
	 * @param bool $withData Whether to create related data (trains, drivers)
	 * @return void
	 */
	function ensureTestCompany(mysqli $conn, int $companyId, bool $withData = true): void {
		// Check if company exists
		$stmt = $conn->prepare("SELECT company_id FROM train_company WHERE company_id = ?");
		$stmt->bind_param("i", $companyId);
		$stmt->execute();
		$exists = $stmt->get_result()->fetch_assoc();
		$stmt->close();
		
		if (!$exists) {
			// Get train_company table structure dynamically
			$tableInfo = getTableColumns($conn, 'train_company');
			$hasColumn = $tableInfo['hasColumn'];
			$required = $tableInfo['required'];
			
			// Build INSERT statement with only existing columns
			$insertCols = ['company_id'];
			$insertVals = [$companyId];
			$bindTypes = 'i';
			
			// Add name column if it exists (check variations)
			$nameCol = null;
			if ($hasColumn['name'] ?? false) {
				$nameCol = 'name';
			} elseif ($hasColumn['company_name'] ?? false) {
				$nameCol = 'company_name';
			}
			
			if ($nameCol) {
				$insertCols[] = $nameCol;
				$insertVals[] = "Test Company $companyId";
				$bindTypes .= 's';
			}
			
			// Add contact_number column if it exists
			if ($hasColumn['contact_number'] ?? false) {
				$insertCols[] = 'contact_number';
				$insertVals[] = "123-456-7890";
				$bindTypes .= 's';
			} elseif ($hasColumn['contact'] ?? false) {
				$insertCols[] = 'contact';
				$insertVals[] = "123-456-7890";
				$bindTypes .= 's';
			} elseif ($hasColumn['phone'] ?? false) {
				$insertCols[] = 'phone';
				$insertVals[] = "123-456-7890";
				$bindTypes .= 's';
			}
			
			// Add other required columns with default values
			foreach ($required as $reqCol) {
				$reqColLower = strtolower($reqCol);
				if ($reqColLower === 'company_id' || ($nameCol && strtolower($nameCol) === $reqColLower)) {
					continue; // Already handled
				}
				
				// Provide default values for common required columns
				if (!in_array($reqCol, $insertCols)) {
					$insertCols[] = $reqCol;
					// Try to infer appropriate default value
					if (strpos($reqColLower, 'name') !== false) {
						$insertVals[] = "Test $reqCol";
						$bindTypes .= 's';
					} elseif (strpos($reqColLower, 'contact') !== false || strpos($reqColLower, 'phone') !== false) {
						$insertVals[] = "123-456-7890";
						$bindTypes .= 's';
					} else {
						// For other types, try to use a safe default
						$insertVals[] = 0;
						$bindTypes .= 'i';
					}
				}
			}
			
			// Build and execute INSERT
			$placeholders = str_repeat('?,', count($insertCols) - 1) . '?';
			$sql = "INSERT INTO train_company (" . implode(', ', $insertCols) . ") VALUES ($placeholders)";
			$insertStmt = $conn->prepare($sql);
			
			// Bind parameters
			$refs = [];
			$refs[] = &$bindTypes;
			foreach ($insertVals as $key => $val) {
				$refs[] = &$insertVals[$key];
			}
			call_user_func_array([$insertStmt, 'bind_param'], $refs);
			
			$insertStmt->execute();
			$insertStmt->close();
		}
		
		if ($withData) {
			// Create test train
			$trainId = $companyId * 10 + 1; // e.g., 96001
			$stmt = $conn->prepare("SELECT train_id FROM train WHERE train_id = ?");
			$stmt->bind_param("i", $trainId);
			$stmt->execute();
			$exists = $stmt->get_result()->fetch_assoc();
			$stmt->close();
			
			if (!$exists) {
				// Get train table structure dynamically
				$tableInfo = getTableColumns($conn, 'train');
				$hasColumn = $tableInfo['hasColumn'];
				$required = $tableInfo['required'];
				
				// Build INSERT statement
				$insertCols = ['train_id', 'company_id'];
				$insertVals = [$trainId, $companyId];
				$bindTypes = 'ii';
				
				// Add optional columns if they exist
				if ($hasColumn['model_name'] ?? false) {
					$insertCols[] = 'model_name';
					$insertVals[] = "Test Model";
					$bindTypes .= 's';
				} elseif ($hasColumn['model'] ?? false) {
					$insertCols[] = 'model';
					$insertVals[] = "Test Model";
					$bindTypes .= 's';
				}
				
				if ($hasColumn['capacity'] ?? false) {
					$insertCols[] = 'capacity';
					$insertVals[] = 100;
					$bindTypes .= 'i';
				}
				
				if ($hasColumn['manufacture_year'] ?? false) {
					$insertCols[] = 'manufacture_year';
					$insertVals[] = 2020;
					$bindTypes .= 'i';
				} elseif ($hasColumn['year'] ?? false) {
					$insertCols[] = 'year';
					$insertVals[] = 2020;
					$bindTypes .= 'i';
				}
				
				// Add other required columns with defaults
				foreach ($required as $reqCol) {
					$reqColLower = strtolower($reqCol);
					if (in_array($reqColLower, ['train_id', 'company_id']) || 
					    ($hasColumn['model_name'] ?? false && $reqColLower === 'model_name') ||
					    ($hasColumn['model'] ?? false && $reqColLower === 'model')) {
						continue; // Already handled
					}
					
					if (!in_array($reqCol, $insertCols)) {
						$insertCols[] = $reqCol;
						// Provide default value
						if (strpos($reqColLower, 'name') !== false || strpos($reqColLower, 'model') !== false) {
							$insertVals[] = "Test $reqCol";
							$bindTypes .= 's';
						} else {
							$insertVals[] = 0;
							$bindTypes .= 'i';
						}
					}
				}
				
				// Build and execute INSERT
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
			}
			
			// Create test driver
			$driverId = $companyId * 10 + 2; // e.g., 96002
			$stmt = $conn->prepare("SELECT driver_id FROM driver WHERE driver_id = ?");
			$stmt->bind_param("i", $driverId);
			$stmt->execute();
			$exists = $stmt->get_result()->fetch_assoc();
			$stmt->close();
			
			if (!$exists) {
				// Get driver table structure dynamically
				$tableInfo = getTableColumns($conn, 'driver');
				$hasColumn = $tableInfo['hasColumn'];
				$required = $tableInfo['required'];
				
				// Build INSERT statement
				$insertCols = ['driver_id', 'company_id'];
				$insertVals = [$driverId, $companyId];
				$bindTypes = 'ii';
				
				// Add optional columns if they exist
				if ($hasColumn['name'] ?? false) {
					$insertCols[] = 'name';
					$insertVals[] = "Test Driver";
					$bindTypes .= 's';
				} elseif ($hasColumn['driver_name'] ?? false) {
					$insertCols[] = 'driver_name';
					$insertVals[] = "Test Driver";
					$bindTypes .= 's';
				}
				
				if ($hasColumn['license_num'] ?? false) {
					$insertCols[] = 'license_num';
					$insertVals[] = "DL-$driverId";
					$bindTypes .= 's';
				} elseif ($hasColumn['license_number'] ?? false) {
					$insertCols[] = 'license_number';
					$insertVals[] = "DL-$driverId";
					$bindTypes .= 's';
				} elseif ($hasColumn['license'] ?? false) {
					$insertCols[] = 'license';
					$insertVals[] = "DL-$driverId";
					$bindTypes .= 's';
				}
				
				if ($hasColumn['salary'] ?? false) {
					$insertCols[] = 'salary';
					$insertVals[] = 50000;
					$bindTypes .= 'i';
				}
				
				// Add other required columns with defaults
				foreach ($required as $reqCol) {
					$reqColLower = strtolower($reqCol);
					if (in_array($reqColLower, ['driver_id', 'company_id']) || 
					    ($hasColumn['name'] ?? false && $reqColLower === 'name') ||
					    ($hasColumn['driver_name'] ?? false && $reqColLower === 'driver_name')) {
						continue; // Already handled
					}
					
					if (!in_array($reqCol, $insertCols)) {
						$insertCols[] = $reqCol;
						// Provide default value
						if (strpos($reqColLower, 'name') !== false) {
							$insertVals[] = "Test $reqCol";
							$bindTypes .= 's';
						} elseif (strpos($reqColLower, 'license') !== false) {
							$insertVals[] = "DL-$driverId";
							$bindTypes .= 's';
						} else {
							$insertVals[] = 0;
							$bindTypes .= 'i';
						}
					}
				}
				
				// Build and execute INSERT
				$placeholders = str_repeat('?,', count($insertCols) - 1) . '?';
				$sql = "INSERT INTO driver (" . implode(', ', $insertCols) . ") VALUES ($placeholders)";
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
	}
	
	// Setup test companies
	ensureTestCompany($conn, $TEST_COMPANY_ID_1, true);  // With data
	ensureTestCompany($conn, $TEST_COMPANY_ID_2, false); // Empty
	
	// Handle POST requests
	if ($_SERVER['REQUEST_METHOD'] == 'POST') {
		if (isset($_POST['call_procedure'])) {
			$paramValue = isset($_POST['param1']) ? trim($_POST['param1']) : '';
			
			if (empty($paramValue)) {
				$message = "Please enter a company_id value";
				$messageType = "error";
			} else {
				$companyId = (int)$paramValue;
				$executedSql = "CALL sp_get_company_overview($companyId)";
				
				try {
					$stmt = $conn->prepare("CALL sp_get_company_overview(?)");
					$stmt->bind_param("i", $companyId);
					$stmt->execute();
					
					// Get first result set (company information)
					$result1 = $stmt->get_result();
					$results['company'] = [];
					while ($row = $result1->fetch_assoc()) {
						$results['company'][] = $row;
					}
					
					// Get second result set (train information)
					$stmt->next_result();
					$result2 = $stmt->get_result();
					$results['train'] = [];
					while ($row = $result2->fetch_assoc()) {
						$results['train'][] = $row;
					}
					
					// Get third result set (driver information)
					$stmt->next_result();
					$result3 = $stmt->get_result();
					$results['driver'] = [];
					while ($row = $result3->fetch_assoc()) {
						$results['driver'][] = $row;
					}
					
					$stmt->close();
					
					$message = "Stored procedure executed successfully!";
					$messageType = "success";
				} catch (mysqli_sql_exception $e) {
					$message = "Error: " . $e->getMessage();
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
	<title>Stored Procedure 2</title>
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
	</style>
</head>
<body>
	<h1>Stored Procedure 2</h1>
	
	<div class="form-group">
		<label for="param1">Parameter 1:</label>
		<input type="number" id="param1" name="param1" value="<?php echo htmlspecialchars($paramValue); ?>" placeholder="Enter company_id (e.g., 9600, 9601, 99999)">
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
	<?php endif; ?>
	
	<?php if (!empty($results)): ?>
		<div class="results">
			<!-- Result Set 1: Company Information -->
			<div class="result-set">
				<h3>Result Set 1: Company Information</h3>
				<p>Rows: <?php echo count($results['company']); ?></p>
				<?php if (empty($results['company'])): ?>
					<p class="empty-result">No company found with the given company_id.</p>
				<?php else: ?>
					<table>
						<thead>
							<tr>
								<?php foreach (array_keys($results['company'][0]) as $col): ?>
									<th><?php echo htmlspecialchars($col); ?></th>
								<?php endforeach; ?>
							</tr>
						</thead>
						<tbody>
							<?php foreach ($results['company'] as $row): ?>
								<tr>
									<?php foreach ($row as $value): ?>
										<td><?php echo htmlspecialchars($value ?? 'NULL'); ?></td>
									<?php endforeach; ?>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
			</div>
			
			<!-- Result Set 2: Train Information -->
			<div class="result-set">
				<h3>Result Set 2: Train Information</h3>
				<p>Rows: <?php echo count($results['train']); ?></p>
				<?php if (empty($results['train'])): ?>
					<p class="empty-result">No trains found for this company.</p>
				<?php else: ?>
					<table>
						<thead>
							<tr>
								<?php foreach (array_keys($results['train'][0]) as $col): ?>
									<th><?php echo htmlspecialchars($col); ?></th>
								<?php endforeach; ?>
							</tr>
						</thead>
						<tbody>
							<?php foreach ($results['train'] as $row): ?>
								<tr>
									<?php foreach ($row as $value): ?>
										<td><?php echo htmlspecialchars($value ?? 'NULL'); ?></td>
									<?php endforeach; ?>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
			</div>
			
			<!-- Result Set 3: Driver Information -->
			<div class="result-set">
				<h3>Result Set 3: Driver Information</h3>
				<p>Rows: <?php echo count($results['driver']); ?></p>
				<?php if (empty($results['driver'])): ?>
					<p class="empty-result">No drivers found for this company.</p>
				<?php else: ?>
					<table>
						<thead>
							<tr>
								<?php foreach (array_keys($results['driver'][0]) as $col): ?>
									<th><?php echo htmlspecialchars($col); ?></th>
								<?php endforeach; ?>
							</tr>
						</thead>
						<tbody>
							<?php foreach ($results['driver'] as $row): ?>
								<tr>
									<?php foreach ($row as $value): ?>
										<td><?php echo htmlspecialchars($value ?? 'NULL'); ?></td>
									<?php endforeach; ?>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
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
