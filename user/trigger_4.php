<?php
	require_once 'db_mysql.php';
	require_once 'test_helpers.php';
	require_once 'trigger_template.php';
	
	// Trigger configuration
	$TRIGGER_TITLE = "4";
	$TRIGGER_NAME = "trg_stop_time_check";
	$TRIGGER_EVENT = "BEFORE INSERT ON stop";
	$TRIGGER_LOGIC = "If arrival_time IS NOT NULL AND departure_time IS NOT NULL AND departure_time < arrival_time, then raises SQLSTATE '45000' with message 'Departure time cannot be earlier than arrival time.'";
	
	// Case descriptions
	$cases = [
		[
			'title' => 'Success - NULL values bypass',
			'description' => 'Inserts stop with arrival_time=NULL or departure_time=NULL. Trigger should NOT fire (bypass check when NULL).'
		],
		[
			'title' => 'Fail - Invalid time order',
			'description' => 'Inserts stop with departure_time < arrival_time. Should fail with trigger error message.'
		],
		[
			'title' => 'Success - Valid time order',
			'description' => 'Inserts stop with departure_time >= arrival_time. Trigger should NOT fire (valid time order).'
		]
	];
	
	$message = '';
	$messageType = '';
	
	// Dedicated test IDs for Trigger 4 (94xx range) - never reuse Trigger 1/2/3 IDs
	$TEST_STOP_IDS = [9401, 9402, 9403];
	
	/**
	 * Get stop table structure to determine required columns and foreign keys
	 * @param mysqli $conn Database connection
	 * @return array ['hasTrainId' => bool, 'hasStationId' => bool, 'hasPlatformId' => bool, 'hasRouteId' => bool, 'isAutoIncrement' => bool, 'requiredCols' => array]
	 */
	function getStopTableStructure(mysqli $conn): array {
		$colStmt = $conn->query("SHOW COLUMNS FROM stop");
		$hasTrainId = false;
		$hasStationId = false;
		$hasPlatformId = false;
		$hasRouteId = false;
		$isAutoIncrement = false;
		$requiredCols = [];
		
		while ($col = $colStmt->fetch_assoc()) {
			$field = strtolower($col['Field']);
			if ($field === 'stop_id') {
				$isAutoIncrement = strpos(strtolower($col['Extra'] ?? ''), 'auto_increment') !== false;
			}
			if ($field === 'train_id') {
				$hasTrainId = true;
			}
			if ($field === 'station_id') {
				$hasStationId = true;
			}
			if ($field === 'platform_id') {
				$hasPlatformId = true;
			}
			if ($field === 'route_id') {
				$hasRouteId = true;
			}
			if ($col['Null'] === 'NO' && $col['Default'] === null && $field !== 'stop_id') {
				$requiredCols[] = $col['Field'];
			}
		}
		
		return [
			'hasTrainId' => $hasTrainId,
			'hasStationId' => $hasStationId,
			'hasPlatformId' => $hasPlatformId,
			'hasRouteId' => $hasRouteId,
			'isAutoIncrement' => $isAutoIncrement,
			'requiredCols' => $requiredCols
		];
	}
	
	/**
	 * Ensure test foreign key rows exist (train, station, platform, route if needed)
	 * @param mysqli $conn Database connection
	 * @return array ['train_id' => int|null, 'station_id' => int|null, 'platform_id' => int|null, 'route_id' => int|null]
	 */
	function ensureTrigger4TestForeignKeys(mysqli $conn): array {
		$structure = getStopTableStructure($conn);
		$result = ['train_id' => null, 'station_id' => null, 'platform_id' => null, 'route_id' => null];
		
		$testStationId = 9400;
		$testPlatformId = 9400;
		
		// Ensure test station exists if needed (for platform FK or separate station_id FK)
		if ($structure['hasStationId'] || $structure['hasPlatformId']) {
			$stmt = $conn->prepare("SELECT station_id FROM train_station WHERE station_id = ?");
			$stmt->bind_param("i", $testStationId);
			$stmt->execute();
			$exists = $stmt->get_result()->fetch_assoc();
			$stmt->close();
			
			if (!$exists) {
				$colStmt = $conn->query("SHOW COLUMNS FROM train_station");
				$hasName = false;
				while ($col = $colStmt->fetch_assoc()) {
					if (strtolower($col['Field']) === 'name' && $col['Null'] === 'NO') {
						$hasName = true;
						break;
					}
				}
				
				if ($hasName) {
					$insertStmt = $conn->prepare("INSERT INTO train_station (station_id, name) VALUES (?, ?)");
					$name = "Test Station 9400";
					$insertStmt->bind_param("is", $testStationId, $name);
					$insertStmt->execute();
					$insertStmt->close();
				} else {
					$insertStmt = $conn->prepare("INSERT INTO train_station (station_id) VALUES (?)");
					$insertStmt->bind_param("i", $testStationId);
					$insertStmt->execute();
					$insertStmt->close();
				}
			}
			$result['station_id'] = $testStationId;
		}
		
		// Ensure test platform exists if needed (composite FK: station_id, platform_id)
		if ($structure['hasPlatformId']) {
			$stmt = $conn->prepare("SELECT station_id, platform_id FROM platform WHERE station_id = ? AND platform_id = ?");
			$stmt->bind_param("ii", $testStationId, $testPlatformId);
			$stmt->execute();
			$exists = $stmt->get_result()->fetch_assoc();
			$stmt->close();
			
			if (!$exists) {
				// Get platform table structure
				$colStmt = $conn->query("SHOW COLUMNS FROM platform");
				$requiredCols = [];
				$hasName = false;
				
				while ($col = $colStmt->fetch_assoc()) {
					$field = strtolower($col['Field']);
					if ($field === 'station_id' || $field === 'platform_id') {
						continue; // Skip PK columns
					}
					if (($field === 'name' || $field === 'platform_name') && $col['Null'] === 'NO' && $col['Default'] === null) {
						$hasName = true;
						$requiredCols[] = $col['Field'];
					}
				}
				
				if ($hasName) {
					$insertStmt = $conn->prepare("INSERT INTO platform (station_id, platform_id, name) VALUES (?, ?, ?)");
					$name = "Test Platform 9400";
					$insertStmt->bind_param("iis", $testStationId, $testPlatformId, $name);
					$insertStmt->execute();
					$insertStmt->close();
				} else {
					$insertStmt = $conn->prepare("INSERT INTO platform (station_id, platform_id) VALUES (?, ?)");
					$insertStmt->bind_param("ii", $testStationId, $testPlatformId);
					$insertStmt->execute();
					$insertStmt->close();
				}
			}
			$result['platform_id'] = $testPlatformId;
		}
		
		// Ensure test train exists if needed
		if ($structure['hasTrainId']) {
			$testTrainId = 9400;
			$stmt = $conn->prepare("SELECT train_id FROM train WHERE train_id = ?");
			$stmt->bind_param("i", $testTrainId);
			$stmt->execute();
			$exists = $stmt->get_result()->fetch_assoc();
			$stmt->close();
			
			if (!$exists) {
				$insertStmt = $conn->prepare("INSERT INTO train (train_id, capacity) VALUES (?, ?)");
				$capacity = 100;
				$insertStmt->bind_param("ii", $testTrainId, $capacity);
				$insertStmt->execute();
				$insertStmt->close();
			}
			$result['train_id'] = $testTrainId;
		}
		
		// Ensure test route exists if needed
		if ($structure['hasRouteId']) {
			$testRouteId = 9400;
			$stmt = $conn->prepare("SELECT route_id FROM route WHERE route_id = ?");
			$stmt->bind_param("i", $testRouteId);
			$stmt->execute();
			$exists = $stmt->get_result()->fetch_assoc();
			$stmt->close();
			
			if (!$exists) {
				$colStmt = $conn->query("SHOW COLUMNS FROM route");
				$hasName = false;
				while ($col = $colStmt->fetch_assoc()) {
					if ((strtolower($col['Field']) === 'name' || strtolower($col['Field']) === 'route_name') && $col['Null'] === 'NO') {
						$hasName = true;
						break;
					}
				}
				
				if ($hasName) {
					$insertStmt = $conn->prepare("INSERT INTO route (route_id, name) VALUES (?, ?)");
					$name = "Test Route 9400";
					$insertStmt->bind_param("is", $testRouteId, $name);
					$insertStmt->execute();
					$insertStmt->close();
				} else {
					$insertStmt = $conn->prepare("INSERT INTO route (route_id) VALUES (?)");
					$insertStmt->bind_param("i", $testRouteId);
					$insertStmt->execute();
					$insertStmt->close();
				}
			}
			$result['route_id'] = $testRouteId;
		}
		
		return $result;
	}
	
	/**
	 * Cleanup test data for Trigger 4 (narrowly scoped to test IDs only)
	 * @param mysqli $conn Database connection
	 * @return void
	 */
	function cleanupTrigger4TestData(mysqli $conn): void {
		global $TEST_STOP_IDS;
		
		// Cleanup stops (only for our test stop_ids)
		$stmt = $conn->prepare("DELETE FROM stop WHERE stop_id IN (?, ?, ?)");
		$stmt->bind_param("iii", $TEST_STOP_IDS[0], $TEST_STOP_IDS[1], $TEST_STOP_IDS[2]);
		$stmt->execute();
		$stmt->close();
	}
	
	/**
	 * Get stop record by ID
	 * @param mysqli $conn Database connection
	 * @param int $stopId Stop ID
	 * @return array|null Stop record or null if not found
	 */
	function getStopRecord(mysqli $conn, int $stopId): ?array {
		$stmt = $conn->prepare("SELECT * FROM stop WHERE stop_id = ?");
		$stmt->bind_param("i", $stopId);
		$stmt->execute();
		$result = $stmt->get_result();
		$row = $result->fetch_assoc();
		$stmt->close();
		return $row;
	}
	
	/**
	 * Build INSERT statement for stop table dynamically
	 * @param mysqli $conn Database connection
	 * @param int $stopId Stop ID
	 * @param string|null $arrivalTime Arrival time (can be NULL)
	 * @param string|null $departureTime Departure time (can be NULL)
	 * @return array ['sql' => string, 'stmt' => mysqli_stmt, 'bindTypes' => string, 'bindValues' => array]
	 */
	function buildStopInsert(mysqli $conn, int $stopId, ?string $arrivalTime, ?string $departureTime): array {
		$structure = getStopTableStructure($conn);
		$fks = ensureTrigger4TestForeignKeys($conn);
		
		$columns = [];
		$placeholders = [];
		$bindTypes = '';
		$bindValues = [];
		
		// Add stop_id if not AUTO_INCREMENT
		if (!$structure['isAutoIncrement']) {
			$columns[] = 'stop_id';
			$placeholders[] = '?';
			$bindTypes .= 'i';
			$bindValues[] = $stopId;
		}
		
		// Add foreign keys if they exist
		if ($structure['hasTrainId'] && $fks['train_id']) {
			$columns[] = 'train_id';
			$placeholders[] = '?';
			$bindTypes .= 'i';
			$bindValues[] = $fks['train_id'];
		}
		
		if ($structure['hasStationId'] && $fks['station_id']) {
			$columns[] = 'station_id';
			$placeholders[] = '?';
			$bindTypes .= 'i';
			$bindValues[] = $fks['station_id'];
		}
		
		if ($structure['hasPlatformId'] && $fks['platform_id']) {
			$columns[] = 'platform_id';
			$placeholders[] = '?';
			$bindTypes .= 'i';
			$bindValues[] = $fks['platform_id'];
		}
		
		if ($structure['hasRouteId'] && $fks['route_id']) {
			$columns[] = 'route_id';
			$placeholders[] = '?';
			$bindTypes .= 'i';
			$bindValues[] = $fks['route_id'];
		}
		
		// Add arrival_time and departure_time
		$columns[] = 'arrival_time';
		$placeholders[] = '?';
		$bindTypes .= 's';
		$bindValues[] = $arrivalTime;
		
		$columns[] = 'departure_time';
		$placeholders[] = '?';
		$bindTypes .= 's';
		$bindValues[] = $departureTime;
		
		$sql = "INSERT INTO stop (" . implode(', ', $columns) . ") VALUES (" . implode(', ', $placeholders) . ")";
		$stmt = $conn->prepare($sql);
		
		return ['sql' => $sql, 'stmt' => $stmt, 'bindTypes' => $bindTypes, 'bindValues' => $bindValues];
	}
	
	/**
	 * Bind parameters to prepared statement (handles NULL values correctly)
	 * @param mysqli_stmt $stmt Prepared statement
	 * @param string $bindTypes Bind types string
	 * @param array $bindValues Values array
	 * @return void
	 */
	function bindStopInsertParams(mysqli_stmt $stmt, string $bindTypes, array $bindValues): void {
		// bind_param requires references, so we need to create refs array
		$refs = [];
		$refs[] = &$bindTypes;
		foreach ($bindValues as $key => $value) {
			$refs[] = &$bindValues[$key];
		}
		call_user_func_array([$stmt, 'bind_param'], $refs);
	}
	
	// Case handler functions
	function run_case_1(mysqli $conn): string {
		global $TEST_STOP_IDS;
		
		// Setup: Cleanup test data
		cleanupTrigger4TestData($conn);
		
		$stopId = $TEST_STOP_IDS[0];
		
		// CASE 1: Success - NULL values bypass
		try {
			// Build INSERT with arrival_time=NULL
			$insertData = buildStopInsert($conn, $stopId, null, '10:00:00');
			$sql = $insertData['sql'];
			$stmt = $insertData['stmt'];
			$bindTypes = $insertData['bindTypes'];
			$bindValues = $insertData['bindValues'];
			
			bindStopInsertParams($stmt, $bindTypes, $bindValues);
			$stmt->execute();
			$affectedRows = $stmt->affected_rows;
			$insertedId = $stmt->insert_id ?: $stopId;
			$stmt->close();
			
			// Verification SELECT
			$record = getStopRecord($conn, $insertedId);
			
			if (!$record) {
				return "CASE 1 ERROR: Stop record was not found after insert.\n\n" .
					"Executed SQL: $sql\n" .
					"Affected rows: $affectedRows\n" .
					"Inserted stop_id: $insertedId";
			}
			
			$arrivalTime = $record['arrival_time'] ?? 'NULL';
			$departureTime = $record['departure_time'] ?? 'NULL';
			
			return "CASE 1 SUCCESS: Trigger correctly bypassed check when arrival_time is NULL.\n\n" .
				"Executed SQL: $sql\n" .
				"Affected rows: $affectedRows\n" .
				"Inserted stop_id: $insertedId\n" .
				"arrival_time: $arrivalTime (NULL - trigger bypassed)\n" .
				"departure_time: $departureTime\n\n" .
				"Final verification SELECT:\n" .
				"stop_id: " . ($record['stop_id'] ?? 'NULL') . "\n" .
				"arrival_time: $arrivalTime\n" .
				"departure_time: $departureTime";
		} catch (mysqli_sql_exception $e) {
			$errorMsg = $e->getMessage();
			$errorCode = $e->getCode();
			return "CASE 1 ERROR: " . $errorMsg . "\nError code: " . $errorCode;
		} catch (Exception $e) {
			return "CASE 1 ERROR: " . $e->getMessage();
		}
	}
	
	function run_case_2(mysqli $conn): string {
		global $TEST_STOP_IDS;
		
		// Setup: Cleanup test data
		cleanupTrigger4TestData($conn);
		
		$stopId = $TEST_STOP_IDS[1];
		
		// CASE 2: Fail - Invalid time order (departure_time < arrival_time)
		try {
			// Build INSERT with departure_time < arrival_time
			$insertData = buildStopInsert($conn, $stopId, '12:00:00', '10:00:00');
			$sql = $insertData['sql'];
			$stmt = $insertData['stmt'];
			$bindTypes = $insertData['bindTypes'];
			$bindValues = $insertData['bindValues'];
			
			bindStopInsertParams($stmt, $bindTypes, $bindValues);
			$stmt->execute();
			$affectedRows = $stmt->affected_rows;
			$stmt->close();
			
			// If we get here, the insert succeeded (unexpected!)
			$record = getStopRecord($conn, $stopId);
			return "CASE 2 FAILED: Insert succeeded but should have been blocked by trigger.\n\n" .
				"Executed SQL: $sql\n" .
				"Affected rows: $affectedRows\n" .
				"The trigger should have prevented insertion when departure_time < arrival_time.";
		} catch (mysqli_sql_exception $e) {
			$errorMsg = $e->getMessage();
			$errorCode = $e->getCode();
			
			// Check for trigger SIGNAL error (SQLSTATE '45000')
			if (strpos($errorMsg, '45000') !== false || 
			    strpos($errorMsg, 'Departure time cannot be earlier than arrival time') !== false ||
			    strpos($errorMsg, 'SIGNAL') !== false) {
				
				// Verify no row was inserted
				$record = getStopRecord($conn, $stopId);
				
				return "CASE 2 SUCCESS: Trigger correctly fired and blocked the operation.\n\n" .
					"Executed SQL: $sql\n" .
					"Affected rows: 0 (insert was blocked)\n" .
					"Error code: $errorCode\n" .
					"Error message: " . $errorMsg . "\n\n" .
					"Final verification SELECT:\n" .
					"stop_id: $stopId\n" .
					"Record exists: " . ($record ? 'YES (unexpected)' : 'NO (correct - insert was blocked)');
			} else {
				$record = getStopRecord($conn, $stopId);
				return "CASE 2 ERROR: Unexpected error occurred.\n\n" .
					"Executed SQL: $sql\n" .
					"Error code: $errorCode\n" .
					"Error message: " . $errorMsg . "\n\n" .
					"Final verification SELECT:\n" .
					"stop_id: $stopId\n" .
					"Record exists: " . ($record ? 'YES' : 'NO');
			}
		} catch (Exception $e) {
			$record = getStopRecord($conn, $stopId);
			return "CASE 2 ERROR: " . $e->getMessage() . "\n\n" .
				"Final verification SELECT:\n" .
				"stop_id: $stopId\n" .
				"Record exists: " . ($record ? 'YES' : 'NO');
		}
	}
	
	function run_case_3(mysqli $conn): string {
		global $TEST_STOP_IDS;
		
		// Setup: Cleanup test data
		cleanupTrigger4TestData($conn);
		
		$stopId = $TEST_STOP_IDS[2];
		
		// CASE 3: Success - Valid time order (departure_time >= arrival_time)
		try {
			// Build INSERT with departure_time >= arrival_time
			$insertData = buildStopInsert($conn, $stopId, '10:00:00', '12:00:00');
			$sql = $insertData['sql'];
			$stmt = $insertData['stmt'];
			$bindTypes = $insertData['bindTypes'];
			$bindValues = $insertData['bindValues'];
			
			bindStopInsertParams($stmt, $bindTypes, $bindValues);
			$stmt->execute();
			$affectedRows = $stmt->affected_rows;
			$insertedId = $stmt->insert_id ?: $stopId;
			$stmt->close();
			
			// Verification SELECT
			$record = getStopRecord($conn, $insertedId);
			
			if (!$record) {
				return "CASE 3 ERROR: Stop record was not found after insert.\n\n" .
					"Executed SQL: $sql\n" .
					"Affected rows: $affectedRows\n" .
					"Inserted stop_id: $insertedId";
			}
			
			$arrivalTime = $record['arrival_time'] ?? 'NULL';
			$departureTime = $record['departure_time'] ?? 'NULL';
			
			// Verify times are correct
			if ($arrivalTime === '10:00:00' && $departureTime === '12:00:00') {
				return "CASE 3 SUCCESS: Trigger correctly allowed insertion with valid time order.\n\n" .
					"Executed SQL: $sql\n" .
					"Affected rows: $affectedRows\n" .
					"Inserted stop_id: $insertedId\n" .
					"arrival_time: $arrivalTime\n" .
					"departure_time: $departureTime (>= arrival_time - trigger allowed)\n\n" .
					"Final verification SELECT:\n" .
					"stop_id: " . ($record['stop_id'] ?? 'NULL') . "\n" .
					"arrival_time: $arrivalTime\n" .
					"departure_time: $departureTime";
			} else {
				return "CASE 3 ERROR: Times were not inserted correctly.\n\n" .
					"Executed SQL: $sql\n" .
					"Affected rows: $affectedRows\n" .
					"Inserted stop_id: $insertedId\n" .
					"Expected arrival_time: 10:00:00\n" .
					"Actual arrival_time: $arrivalTime\n" .
					"Expected departure_time: 12:00:00\n" .
					"Actual departure_time: $departureTime\n\n" .
					"Final verification SELECT:\n" .
					"stop_id: " . ($record['stop_id'] ?? 'NULL') . "\n" .
					"arrival_time: $arrivalTime\n" .
					"departure_time: $departureTime";
			}
		} catch (mysqli_sql_exception $e) {
			$errorMsg = $e->getMessage();
			$errorCode = $e->getCode();
			return "CASE 3 ERROR: " . $errorMsg . "\nError code: " . $errorCode;
		} catch (Exception $e) {
			return "CASE 3 ERROR: " . $e->getMessage();
		}
	}
	
	// Handle POST requests
	if ($_SERVER['REQUEST_METHOD'] == 'POST') {
		if (isset($_POST['case'])) {
			try {
				$case = $_POST['case'];
				
				if ($case == '1') {
					$message = run_case_1($conn);
					$messageType = "success";
				} elseif ($case == '2') {
					$result = run_case_2($conn);
					$message = $result;
					// Determine message type based on result
					if (strpos($result, 'SUCCESS') !== false) {
						$messageType = "success";
					} elseif (strpos($result, 'ERROR') !== false || strpos($result, 'FAILED') !== false) {
						$messageType = "error";
					} else {
						$messageType = "info";
					}
				} elseif ($case == '3') {
					$message = run_case_3($conn);
					$messageType = "success";
				}
			} catch (mysqli_sql_exception $e) {
				$message = "Database error: " . $e->getMessage();
				$messageType = "error";
			} catch (Exception $e) {
				$message = "Error: " . $e->getMessage();
				$messageType = "error";
			}
		}
	}
	
	// Render the page using template (same as trigger_1.php)
	renderTriggerPage($TRIGGER_TITLE, $TRIGGER_NAME, $TRIGGER_EVENT, $TRIGGER_LOGIC, $cases, $message, $messageType);
?>
