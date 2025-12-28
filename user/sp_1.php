<?php
	require_once 'db_mysql.php';
	
	$message = '';
	$messageType = '';
	$results = [];
	$executedSql = '';
	$paramValue = '';
	
	// Test station IDs
	$TEST_STATION_ID_1 = 9500;  // With test data
	$TEST_STATION_ID_2 = 9501;  // Empty (no related data)
	$TEST_STATION_ID_3 = 99999; // Non-existent
	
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
	 * Ensure test station exists with test data
	 * @param mysqli $conn Database connection
	 * @param int $stationId Station ID
	 * @param bool $withData Whether to create related data (platforms, lounges, personnel)
	 * @return void
	 */
	function ensureTestStation(mysqli $conn, int $stationId, bool $withData = true): void {
		// Check if station exists
		$stmt = $conn->prepare("SELECT station_id FROM train_station WHERE station_id = ?");
		$stmt->bind_param("i", $stationId);
		$stmt->execute();
		$exists = $stmt->get_result()->fetch_assoc();
		$stmt->close();
		
		if (!$exists) {
			// Get train_station table structure dynamically
			$tableInfo = getTableColumns($conn, 'train_station');
			$hasColumn = $tableInfo['hasColumn'];
			$required = $tableInfo['required'];
			
			// Build INSERT statement with only existing columns
			$insertCols = ['station_id'];
			$insertVals = [$stationId];
			$bindTypes = 'i';
			
			// Add name column if it exists (check variations)
			$nameCol = null;
			if ($hasColumn['name'] ?? false) {
				$nameCol = 'name';
			} elseif ($hasColumn['station_name'] ?? false) {
				$nameCol = 'station_name';
			}
			
			if ($nameCol) {
				$insertCols[] = $nameCol;
				$insertVals[] = "Test Station $stationId";
				$bindTypes .= 's';
			}
			
			// Add address column if it exists
			if ($hasColumn['address'] ?? false) {
				$insertCols[] = 'address';
				$insertVals[] = "Test Address $stationId";
				$bindTypes .= 's';
			}
			
			// Add other required columns with default values
			foreach ($required as $reqCol) {
				$reqColLower = strtolower($reqCol);
				if ($reqColLower === 'station_id' || ($nameCol && strtolower($nameCol) === $reqColLower)) {
					continue; // Already handled
				}
				
				// Provide default values for common required columns
				if (!in_array($reqCol, $insertCols)) {
					$insertCols[] = $reqCol;
					// Try to infer appropriate default value
					if (strpos($reqColLower, 'name') !== false) {
						$insertVals[] = "Test $reqCol";
						$bindTypes .= 's';
					} elseif (strpos($reqColLower, 'address') !== false || strpos($reqColLower, 'location') !== false) {
						$insertVals[] = "Test Address";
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
			$sql = "INSERT INTO train_station (" . implode(', ', $insertCols) . ") VALUES ($placeholders)";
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
			// Create test platform
			$platformId = $stationId * 10 + 1; // e.g., 95001
			$stmt = $conn->prepare("SELECT platform_id FROM platform WHERE station_id = ? AND platform_id = ?");
			$stmt->bind_param("ii", $stationId, $platformId);
			$stmt->execute();
			$exists = $stmt->get_result()->fetch_assoc();
			$stmt->close();
			
			if (!$exists) {
				// Get platform table structure dynamically
				$tableInfo = getTableColumns($conn, 'platform');
				$hasColumn = $tableInfo['hasColumn'];
				$required = $tableInfo['required'];
				
				// Build INSERT statement
				$insertCols = ['station_id', 'platform_id'];
				$insertVals = [$stationId, $platformId];
				$bindTypes = 'ii';
				
				// Add optional columns if they exist
				if ($hasColumn['name'] ?? false) {
					$insertCols[] = 'name';
					$insertVals[] = "Platform 1";
					$bindTypes .= 's';
				} elseif ($hasColumn['platform_name'] ?? false) {
					$insertCols[] = 'platform_name';
					$insertVals[] = "Platform 1";
					$bindTypes .= 's';
				}
				
				if ($hasColumn['is_active'] ?? false) {
					$insertCols[] = 'is_active';
					$insertVals[] = 1;
					$bindTypes .= 'i';
				}
				
				if ($hasColumn['length_in_meters'] ?? false) {
					$insertCols[] = 'length_in_meters';
					$insertVals[] = 200;
					$bindTypes .= 'i';
				} elseif ($hasColumn['length'] ?? false) {
					$insertCols[] = 'length';
					$insertVals[] = 200;
					$bindTypes .= 'i';
				}
				
				// Add other required columns with defaults
				foreach ($required as $reqCol) {
					$reqColLower = strtolower($reqCol);
					if (in_array($reqColLower, ['station_id', 'platform_id']) || 
					    ($hasColumn['name'] ?? false && $reqColLower === 'name') ||
					    ($hasColumn['platform_name'] ?? false && $reqColLower === 'platform_name')) {
						continue; // Already handled
					}
					
					if (!in_array($reqCol, $insertCols)) {
						$insertCols[] = $reqCol;
						// Provide default value
						if (strpos($reqColLower, 'name') !== false) {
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
				$sql = "INSERT INTO platform (" . implode(', ', $insertCols) . ") VALUES ($placeholders)";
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
			
			// Create test lounge
			$loungeId = $stationId * 10 + 2; // e.g., 95002
			$stmt = $conn->prepare("SELECT lounge_id FROM lounge WHERE station_id = ? AND lounge_id = ?");
			$stmt->bind_param("ii", $stationId, $loungeId);
			$stmt->execute();
			$exists = $stmt->get_result()->fetch_assoc();
			$stmt->close();
			
			if (!$exists) {
				// Get lounge table structure dynamically
				$tableInfo = getTableColumns($conn, 'lounge');
				$hasColumn = $tableInfo['hasColumn'];
				$required = $tableInfo['required'];
				
				// Build INSERT statement
				$insertCols = ['station_id', 'lounge_id'];
				$insertVals = [$stationId, $loungeId];
				$bindTypes = 'ii';
				
				// Add optional columns if they exist
				if ($hasColumn['name'] ?? false) {
					$insertCols[] = 'name';
					$insertVals[] = "VIP Lounge";
					$bindTypes .= 's';
				} elseif ($hasColumn['lounge_name'] ?? false) {
					$insertCols[] = 'lounge_name';
					$insertVals[] = "VIP Lounge";
					$bindTypes .= 's';
				}
				
				if ($hasColumn['capacity'] ?? false) {
					$insertCols[] = 'capacity';
					$insertVals[] = 50;
					$bindTypes .= 'i';
				}
				
				if ($hasColumn['service_type'] ?? false) {
					$insertCols[] = 'service_type';
					$insertVals[] = "Premium";
					$bindTypes .= 's';
				}
				
				// Add other required columns with defaults
				foreach ($required as $reqCol) {
					$reqColLower = strtolower($reqCol);
					if (in_array($reqColLower, ['station_id', 'lounge_id']) || 
					    ($hasColumn['name'] ?? false && $reqColLower === 'name') ||
					    ($hasColumn['lounge_name'] ?? false && $reqColLower === 'lounge_name')) {
						continue; // Already handled
					}
					
					if (!in_array($reqCol, $insertCols)) {
						$insertCols[] = $reqCol;
						// Provide default value
						if (strpos($reqColLower, 'name') !== false) {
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
				$sql = "INSERT INTO lounge (" . implode(', ', $insertCols) . ") VALUES ($placeholders)";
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
			
			// Create test personnel
			$personnelId = $stationId * 10 + 3; // e.g., 95003
			$stmt = $conn->prepare("SELECT personnel_id FROM personnel WHERE station_id = ? AND personnel_id = ?");
			$stmt->bind_param("ii", $stationId, $personnelId);
			$stmt->execute();
			$exists = $stmt->get_result()->fetch_assoc();
			$stmt->close();
			
			if (!$exists) {
				// Get personnel table structure dynamically
				$tableInfo = getTableColumns($conn, 'personnel');
				$hasColumn = $tableInfo['hasColumn'];
				$required = $tableInfo['required'];
				
				// Build INSERT statement
				$insertCols = ['personnel_id', 'station_id'];
				$insertVals = [$personnelId, $stationId];
				$bindTypes = 'ii';
				
				// Add optional columns if they exist
				if ($hasColumn['name'] ?? false) {
					$insertCols[] = 'name';
					$insertVals[] = "Test Personnel";
					$bindTypes .= 's';
				} elseif ($hasColumn['personnel_name'] ?? false) {
					$insertCols[] = 'personnel_name';
					$insertVals[] = "Test Personnel";
					$bindTypes .= 's';
				}
				
				// Ensure manager exists if needed
				$managerId = null;
				if ($hasColumn['manager_id'] ?? false) {
					$managerId = 9500;
					$mgrStmt = $conn->prepare("SELECT manager_id FROM manager_department WHERE manager_id = ?");
					$mgrStmt->bind_param("i", $managerId);
					$mgrStmt->execute();
					$mgrExists = $mgrStmt->get_result()->fetch_assoc();
					$mgrStmt->close();
					
					if (!$mgrExists) {
						$mgrInsert = $conn->prepare("INSERT INTO manager_department (manager_id) VALUES (?)");
						$mgrInsert->bind_param("i", $managerId);
						$mgrInsert->execute();
						$mgrInsert->close();
					}
					
					$insertCols[] = 'manager_id';
					$insertVals[] = $managerId;
					$bindTypes .= 'i';
				}
				
				// Add other required columns with defaults
				foreach ($required as $reqCol) {
					$reqColLower = strtolower($reqCol);
					if (in_array($reqColLower, ['personnel_id', 'station_id', 'manager_id']) || 
					    ($hasColumn['name'] ?? false && $reqColLower === 'name') ||
					    ($hasColumn['personnel_name'] ?? false && $reqColLower === 'personnel_name')) {
						continue; // Already handled
					}
					
					if (!in_array($reqCol, $insertCols)) {
						$insertCols[] = $reqCol;
						// Provide default value
						if (strpos($reqColLower, 'name') !== false) {
							$insertVals[] = "Test $reqCol";
							$bindTypes .= 's';
						} elseif (strpos($reqColLower, 'shift') !== false) {
							$insertVals[] = "08:00-16:00";
							$bindTypes .= 's';
						} else {
							$insertVals[] = 0;
							$bindTypes .= 'i';
						}
					}
				}
				
				// Build and execute INSERT
				$placeholders = str_repeat('?,', count($insertCols) - 1) . '?';
				$sql = "INSERT INTO personnel (" . implode(', ', $insertCols) . ") VALUES ($placeholders)";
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
	
	// Setup test stations
	ensureTestStation($conn, $TEST_STATION_ID_1, true);  // With data
	ensureTestStation($conn, $TEST_STATION_ID_2, false); // Empty
	
	// Handle POST requests
	if ($_SERVER['REQUEST_METHOD'] == 'POST') {
		if (isset($_POST['call_procedure'])) {
			$paramValue = isset($_POST['param1']) ? trim($_POST['param1']) : '';
			
			if (empty($paramValue)) {
				$message = "Please enter a station_id value";
				$messageType = "error";
			} else {
				$stationId = (int)$paramValue;
				$executedSql = "CALL sp_get_station_overview($stationId)";
				
				try {
					$stmt = $conn->prepare("CALL sp_get_station_overview(?)");
					$stmt->bind_param("i", $stationId);
					$stmt->execute();
					
					// Get first result set (station information)
					$result1 = $stmt->get_result();
					$results['station'] = [];
					while ($row = $result1->fetch_assoc()) {
						$results['station'][] = $row;
					}
					
					// Get second result set (platform information)
					$stmt->next_result();
					$result2 = $stmt->get_result();
					$results['platform'] = [];
					while ($row = $result2->fetch_assoc()) {
						$results['platform'][] = $row;
					}
					
					// Get third result set (lounge information)
					$stmt->next_result();
					$result3 = $stmt->get_result();
					$results['lounge'] = [];
					while ($row = $result3->fetch_assoc()) {
						$results['lounge'][] = $row;
					}
					
					// Get fourth result set (personnel count)
					$stmt->next_result();
					$result4 = $stmt->get_result();
					$results['personnel'] = [];
					while ($row = $result4->fetch_assoc()) {
						$results['personnel'][] = $row;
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
	<title>Stored Procedure 1</title>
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
	<h1>Stored Procedure 1</h1>
	
	<div class="form-group">
		<label for="param1">Parameter 1:</label>
		<input type="number" id="param1" name="param1" value="<?php echo htmlspecialchars($paramValue); ?>" placeholder="Enter station_id (e.g., 9500, 9501, 99999)">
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
			<!-- Result Set 1: Station Information -->
			<div class="result-set">
				<h3>Result Set 1: Station Information</h3>
				<p>Rows: <?php echo count($results['station']); ?></p>
				<?php if (empty($results['station'])): ?>
					<p class="empty-result">No station found with the given station_id.</p>
				<?php else: ?>
					<table>
						<thead>
							<tr>
								<?php foreach (array_keys($results['station'][0]) as $col): ?>
									<th><?php echo htmlspecialchars($col); ?></th>
								<?php endforeach; ?>
							</tr>
						</thead>
						<tbody>
							<?php foreach ($results['station'] as $row): ?>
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
			
			<!-- Result Set 2: Platform Information -->
			<div class="result-set">
				<h3>Result Set 2: Platform Information</h3>
				<p>Rows: <?php echo count($results['platform']); ?></p>
				<?php if (empty($results['platform'])): ?>
					<p class="empty-result">No platforms found for this station.</p>
				<?php else: ?>
					<table>
						<thead>
							<tr>
								<?php foreach (array_keys($results['platform'][0]) as $col): ?>
									<th><?php echo htmlspecialchars($col); ?></th>
								<?php endforeach; ?>
							</tr>
						</thead>
						<tbody>
							<?php foreach ($results['platform'] as $row): ?>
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
			
			<!-- Result Set 3: Lounge Information -->
			<div class="result-set">
				<h3>Result Set 3: Lounge Information</h3>
				<p>Rows: <?php echo count($results['lounge']); ?></p>
				<?php if (empty($results['lounge'])): ?>
					<p class="empty-result">No lounges found for this station.</p>
				<?php else: ?>
					<table>
						<thead>
							<tr>
								<?php foreach (array_keys($results['lounge'][0]) as $col): ?>
									<th><?php echo htmlspecialchars($col); ?></th>
								<?php endforeach; ?>
							</tr>
						</thead>
						<tbody>
							<?php foreach ($results['lounge'] as $row): ?>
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
			
			<!-- Result Set 4: Personnel Count -->
			<div class="result-set">
				<h3>Result Set 4: Personnel Count</h3>
				<p>Rows: <?php echo count($results['personnel']); ?></p>
				<?php if (empty($results['personnel'])): ?>
					<p class="empty-result">No personnel count returned.</p>
				<?php else: ?>
					<table>
						<thead>
							<tr>
								<?php foreach (array_keys($results['personnel'][0]) as $col): ?>
									<th><?php echo htmlspecialchars($col); ?></th>
								<?php endforeach; ?>
							</tr>
						</thead>
						<tbody>
							<?php foreach ($results['personnel'] as $row): ?>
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
