<?php
	require_once 'db_mysql.php';
	require_once 'test_helpers.php';
	require_once 'trigger_template.php';
	
	// Trigger configuration
	$TRIGGER_TITLE = "3";
	$TRIGGER_NAME = "trg_personnel_default_shift";
	$TRIGGER_EVENT = "BEFORE INSERT ON personnel";
	$TRIGGER_LOGIC = "If NEW.shift_hours is NULL or empty string, set it to '08:00-16:00'. Otherwise, leave it unchanged.";
	
	// Case descriptions (EXACTLY 2 cases)
	$cases = [
		[
			'title' => 'Default assignment when shift is empty',
			'description' => 'Inserts personnel with shift_hours=NULL. Trigger should set it to default \'08:00-16:00\'.'
		],
		[
			'title' => 'Pass-through when shift is provided',
			'description' => 'Inserts personnel with shift_hours=\'16:00-00:00\' (non-empty). Trigger should not modify it, value remains unchanged.'
		]
	];
	
	$message = '';
	$messageType = '';
	
	// Dedicated test IDs for Trigger 3 (93xx range) - never reuse Trigger 1/2 IDs
	$TEST_PERSONNEL_IDS = [9301, 9302];
	$TEST_STATION_ID = 9300;
	$TEST_MANAGER_ID = 9300;
	
	/**
	 * Ensure test manager exists in manager_department (for foreign key constraint)
	 * @param mysqli $conn Database connection
	 * @return void
	 */
	function ensureTrigger3TestManager(mysqli $conn): void {
		global $TEST_MANAGER_ID;
		
		// Check if manager exists
		$stmt = $conn->prepare("SELECT manager_id FROM manager_department WHERE manager_id = ?");
		$stmt->bind_param("i", $TEST_MANAGER_ID);
		$stmt->execute();
		$result = $stmt->get_result();
		$exists = $result->fetch_assoc();
		$stmt->close();
		
		if (!$exists) {
			// Get manager_department table structure to determine required columns
			$colStmt = $conn->query("SHOW COLUMNS FROM manager_department");
			$requiredCols = [];
			$hasName = false;
			$hasDepartmentName = false;
			
			while ($col = $colStmt->fetch_assoc()) {
				$field = strtolower($col['Field']);
				if ($field === 'manager_id') {
					continue; // Skip PK
				}
				if (($field === 'name' || $field === 'manager_name') && 
				    $col['Null'] === 'NO' && $col['Default'] === null) {
					$hasName = true;
					$requiredCols[] = $col['Field'];
				}
				if (($field === 'department_name' || $field === 'department') && 
				    $col['Null'] === 'NO' && $col['Default'] === null) {
					$hasDepartmentName = true;
					$requiredCols[] = $col['Field'];
				}
			}
			
			// Check if AUTO_INCREMENT
			$isAutoIncrement = false;
			$colStmt = $conn->query("SHOW COLUMNS FROM manager_department WHERE Field = 'manager_id'");
			if ($col = $colStmt->fetch_assoc()) {
				$isAutoIncrement = strpos(strtolower($col['Extra']), 'auto_increment') !== false;
			}
			
			try {
				if ($isAutoIncrement) {
					// If AUTO_INCREMENT, insert without manager_id and get the ID
					if ($hasName && $hasDepartmentName) {
						$insertStmt = $conn->prepare("INSERT INTO manager_department (name, department_name) VALUES (?, ?)");
						$name = "Test Manager $TEST_MANAGER_ID";
						$deptName = "Test Department";
						$insertStmt->bind_param("ss", $name, $deptName);
						$insertStmt->execute();
						$insertStmt->close();
						$GLOBALS['TEST_MANAGER_ID'] = $conn->insert_id;
					} elseif ($hasName) {
						$insertStmt = $conn->prepare("INSERT INTO manager_department (name) VALUES (?)");
						$name = "Test Manager $TEST_MANAGER_ID";
						$insertStmt->bind_param("s", $name);
						$insertStmt->execute();
						$insertStmt->close();
						$GLOBALS['TEST_MANAGER_ID'] = $conn->insert_id;
					} else {
						$insertStmt = $conn->prepare("INSERT INTO manager_department () VALUES ()");
						$insertStmt->execute();
						$insertStmt->close();
						$GLOBALS['TEST_MANAGER_ID'] = $conn->insert_id;
					}
				} else {
					// Not AUTO_INCREMENT, include manager_id
					if ($hasName && $hasDepartmentName) {
						$insertStmt = $conn->prepare("INSERT INTO manager_department (manager_id, name, department_name) VALUES (?, ?, ?)");
						$name = "Test Manager $TEST_MANAGER_ID";
						$deptName = "Test Department";
						$insertStmt->bind_param("iss", $TEST_MANAGER_ID, $name, $deptName);
						$insertStmt->execute();
						$insertStmt->close();
					} elseif ($hasName) {
						$insertStmt = $conn->prepare("INSERT INTO manager_department (manager_id, name) VALUES (?, ?)");
						$name = "Test Manager $TEST_MANAGER_ID";
						$insertStmt->bind_param("is", $TEST_MANAGER_ID, $name);
						$insertStmt->execute();
						$insertStmt->close();
					} else {
						$insertStmt = $conn->prepare("INSERT INTO manager_department (manager_id) VALUES (?)");
						$insertStmt->bind_param("i", $TEST_MANAGER_ID);
						$insertStmt->execute();
						$insertStmt->close();
					}
				}
			} catch (Exception $e) {
				// If creation fails, try to use existing manager
				$fallbackStmt = $conn->query("SELECT manager_id FROM manager_department LIMIT 1");
				$fallbackRow = $fallbackStmt->fetch_assoc();
				if ($fallbackRow) {
					$GLOBALS['TEST_MANAGER_ID'] = (int)$fallbackRow['manager_id'];
				} else {
					throw new Exception("Cannot create test manager and no existing managers found: " . $e->getMessage());
				}
			}
		}
	}
	
	/**
	 * Ensure test station exists (for foreign key constraint)
	 * @param mysqli $conn Database connection
	 * @return void
	 */
	function ensureTrigger3TestStation(mysqli $conn): void {
		global $TEST_STATION_ID;
		
		// Check if station exists
		$stmt = $conn->prepare("SELECT station_id FROM train_station WHERE station_id = ?");
		$stmt->bind_param("i", $TEST_STATION_ID);
		$stmt->execute();
		$result = $stmt->get_result();
		$exists = $result->fetch_assoc();
		$stmt->close();
		
		if (!$exists) {
			// Get train_station table structure to determine required columns
			$colStmt = $conn->query("SHOW COLUMNS FROM train_station");
			$hasName = false;
			
			while ($col = $colStmt->fetch_assoc()) {
				$field = strtolower($col['Field']);
				if (($field === 'name' || $field === 'station_name') && 
				    $col['Null'] === 'NO' && $col['Default'] === null) {
					$hasName = true;
					break;
				}
			}
			
			// Check if AUTO_INCREMENT
			$isAutoIncrement = false;
			$colStmt = $conn->query("SHOW COLUMNS FROM train_station WHERE Field = 'station_id'");
			if ($col = $colStmt->fetch_assoc()) {
				$isAutoIncrement = strpos(strtolower($col['Extra']), 'auto_increment') !== false;
			}
			
			try {
				if ($isAutoIncrement) {
					if ($hasName) {
						$insertStmt = $conn->prepare("INSERT INTO train_station (name) VALUES (?)");
						$name = "Test Station $TEST_STATION_ID";
						$insertStmt->bind_param("s", $name);
						$insertStmt->execute();
						$insertStmt->close();
						// Update global with actual inserted ID
						$GLOBALS['TEST_STATION_ID'] = $conn->insert_id;
					} else {
						$insertStmt = $conn->prepare("INSERT INTO train_station () VALUES ()");
						$insertStmt->execute();
						$insertStmt->close();
						$GLOBALS['TEST_STATION_ID'] = $conn->insert_id;
					}
				} else {
					if ($hasName) {
						$insertStmt = $conn->prepare("INSERT INTO train_station (station_id, name) VALUES (?, ?)");
						$name = "Test Station $TEST_STATION_ID";
						$insertStmt->bind_param("is", $TEST_STATION_ID, $name);
						$insertStmt->execute();
						$insertStmt->close();
					} else {
						$insertStmt = $conn->prepare("INSERT INTO train_station (station_id) VALUES (?)");
						$insertStmt->bind_param("i", $TEST_STATION_ID);
						$insertStmt->execute();
						$insertStmt->close();
					}
				}
			} catch (Exception $e) {
				// If creation fails, try to use existing station
				$fallbackStmt = $conn->query("SELECT station_id FROM train_station LIMIT 1");
				$fallbackRow = $fallbackStmt->fetch_assoc();
				if ($fallbackRow) {
					$GLOBALS['TEST_STATION_ID'] = (int)$fallbackRow['station_id'];
				} else {
					throw new Exception("Cannot create test station and no existing stations found: " . $e->getMessage());
				}
			}
		}
	}
	
	/**
	 * Cleanup test data for Trigger 3 (narrowly scoped to test IDs only)
	 * @param mysqli $conn Database connection
	 * @return void
	 */
	function cleanupTrigger3TestData(mysqli $conn): void {
		global $TEST_PERSONNEL_IDS, $TEST_MANAGER_ID;
		
		// Cleanup personnel (only for our test personnel_ids)
		$stmt = $conn->prepare("DELETE FROM personnel WHERE personnel_id IN (?, ?)");
		$stmt->bind_param("ii", $TEST_PERSONNEL_IDS[0], $TEST_PERSONNEL_IDS[1]);
		$stmt->execute();
		$stmt->close();
		
		// Optionally cleanup test manager_department row (only if it's our test ID)
		// Note: We keep it by default to avoid FK issues, but can delete if needed
		// $stmt = $conn->prepare("DELETE FROM manager_department WHERE manager_id = ?");
		// $stmt->bind_param("i", $TEST_MANAGER_ID);
		// $stmt->execute();
		// $stmt->close();
	}
	
	/**
	 * Get personnel record by ID
	 * @param mysqli $conn Database connection
	 * @param int $personnelId Personnel ID
	 * @return array|null Personnel record or null if not found
	 */
	function getPersonnelRecord(mysqli $conn, int $personnelId): ?array {
		$stmt = $conn->prepare("SELECT * FROM personnel WHERE personnel_id = ?");
		$stmt->bind_param("i", $personnelId);
		$stmt->execute();
		$result = $stmt->get_result();
		$row = $result->fetch_assoc();
		$stmt->close();
		return $row;
	}
	
	// Case handler functions
	function run_case_1(mysqli $conn): string {
		global $TEST_PERSONNEL_IDS, $TEST_STATION_ID, $TEST_MANAGER_ID;
		
		// Setup: Cleanup test data and ensure foreign keys exist
		cleanupTrigger3TestData($conn);
		ensureTrigger3TestStation($conn);
		ensureTrigger3TestManager($conn);
		
		$personnelId = $TEST_PERSONNEL_IDS[0];
		
		// CASE 1: Default assignment when shift is empty (NULL or '')
		try {
			// Check if personnel table has foreign key columns
			$colStmt = $conn->query("SHOW COLUMNS FROM personnel");
			$hasStationId = false;
			$hasManagerId = false;
			$hasName = false;
			
			while ($col = $colStmt->fetch_assoc()) {
				$field = strtolower($col['Field']);
				if ($field === 'station_id') {
					$hasStationId = true;
				}
				if ($field === 'manager_id') {
					$hasManagerId = true;
				}
				if ($field === 'name' || $field === 'full_name' || $field === 'personnel_name') {
					$hasName = true;
				}
			}
			
			// Build INSERT statement - always include manager_id if it exists
			$name = "Test Person 1";
			$shiftHours = null;  // NULL to trigger default
			
			if ($hasManagerId && $hasStationId && $hasName) {
				$sql = "INSERT INTO personnel (personnel_id, name, manager_id, station_id, shift_hours) VALUES (?, ?, ?, ?, ?)";
				$stmt = $conn->prepare($sql);
				$stmt->bind_param("isiis", $personnelId, $name, $TEST_MANAGER_ID, $TEST_STATION_ID, $shiftHours);
			} elseif ($hasManagerId && $hasName) {
				$sql = "INSERT INTO personnel (personnel_id, name, manager_id, shift_hours) VALUES (?, ?, ?, ?)";
				$stmt = $conn->prepare($sql);
				$stmt->bind_param("isis", $personnelId, $name, $TEST_MANAGER_ID, $shiftHours);
			} elseif ($hasStationId && $hasName) {
				$sql = "INSERT INTO personnel (personnel_id, name, station_id, shift_hours) VALUES (?, ?, ?, ?)";
				$stmt = $conn->prepare($sql);
				$stmt->bind_param("isis", $personnelId, $name, $TEST_STATION_ID, $shiftHours);
			} elseif ($hasName) {
				$sql = "INSERT INTO personnel (personnel_id, name, shift_hours) VALUES (?, ?, ?)";
				$stmt = $conn->prepare($sql);
				$stmt->bind_param("iss", $personnelId, $name, $shiftHours);
			} elseif ($hasManagerId) {
				$sql = "INSERT INTO personnel (personnel_id, manager_id, shift_hours) VALUES (?, ?, ?)";
				$stmt = $conn->prepare($sql);
				$stmt->bind_param("iis", $personnelId, $TEST_MANAGER_ID, $shiftHours);
			} elseif ($hasStationId) {
				$sql = "INSERT INTO personnel (personnel_id, station_id, shift_hours) VALUES (?, ?, ?)";
				$stmt = $conn->prepare($sql);
				$stmt->bind_param("iis", $personnelId, $TEST_STATION_ID, $shiftHours);
			} else {
				$sql = "INSERT INTO personnel (personnel_id, shift_hours) VALUES (?, ?)";
				$stmt = $conn->prepare($sql);
				$stmt->bind_param("is", $personnelId, $shiftHours);
			}
			
			$stmt->execute();
			$affectedRows = $stmt->affected_rows;
			$stmt->close();
			
			// Verification SELECT
			$record = getPersonnelRecord($conn, $personnelId);
			
			if (!$record) {
				return "CASE 1 ERROR: Personnel record was not found after insert.\n\n" .
					"Executed SQL: $sql\n" .
					"Affected rows: $affectedRows\n" .
					"Inserted personnel_id: $personnelId";
			}
			
			$finalShiftHours = $record['shift_hours'] ?? 'NULL';
			$expectedValue = '08:00-16:00';
			
			if ($finalShiftHours === $expectedValue) {
				return "CASE 1 SUCCESS: Trigger correctly set default shift_hours value.\n\n" .
					"Executed SQL: $sql\n" .
					"Affected rows: $affectedRows\n" .
					"Inserted personnel_id: $personnelId\n" .
					"Initial shift_hours: NULL\n" .
					"Final shift_hours: $finalShiftHours (trigger set default)\n\n" .
					"Final verification SELECT:\n" .
					"personnel_id: " . ($record['personnel_id'] ?? 'NULL') . "\n" .
					"shift_hours: $finalShiftHours\n" .
					"name: " . ($record['name'] ?? 'NULL');
			} else {
				return "CASE 1 ERROR: Trigger did not set default value correctly.\n\n" .
					"Executed SQL: $sql\n" .
					"Affected rows: $affectedRows\n" .
					"Inserted personnel_id: $personnelId\n" .
					"Expected shift_hours: $expectedValue\n" .
					"Actual shift_hours: $finalShiftHours\n\n" .
					"Final verification SELECT:\n" .
					"personnel_id: " . ($record['personnel_id'] ?? 'NULL') . "\n" .
					"shift_hours: $finalShiftHours\n" .
					"name: " . ($record['name'] ?? 'NULL');
			}
		} catch (mysqli_sql_exception $e) {
			$errorMsg = $e->getMessage();
			$errorCode = $e->getCode();
			return "CASE 1 ERROR: " . $errorMsg . "\nError code: " . $errorCode;
		} catch (Exception $e) {
			return "CASE 1 ERROR: " . $e->getMessage();
		}
	}
	
	function run_case_2(mysqli $conn): string {
		global $TEST_PERSONNEL_IDS, $TEST_STATION_ID, $TEST_MANAGER_ID;
		
		// Setup: Cleanup test data and ensure foreign keys exist
		cleanupTrigger3TestData($conn);
		ensureTrigger3TestStation($conn);
		ensureTrigger3TestManager($conn);
		
		$personnelId = $TEST_PERSONNEL_IDS[1];
		
		// CASE 2: Pass-through when shift is provided (no change)
		try {
			// Check if personnel table has foreign key columns
			$colStmt = $conn->query("SHOW COLUMNS FROM personnel");
			$hasStationId = false;
			$hasManagerId = false;
			$hasName = false;
			
			while ($col = $colStmt->fetch_assoc()) {
				$field = strtolower($col['Field']);
				if ($field === 'station_id') {
					$hasStationId = true;
				}
				if ($field === 'manager_id') {
					$hasManagerId = true;
				}
				if ($field === 'name' || $field === 'full_name' || $field === 'personnel_name') {
					$hasName = true;
				}
			}
			
			$customShiftHours = '16:00-00:00';  // Non-empty value
			$name = "Test Person 2";
			
			// Build INSERT statement - always include manager_id if it exists
			if ($hasManagerId && $hasStationId && $hasName) {
				$sql = "INSERT INTO personnel (personnel_id, name, manager_id, station_id, shift_hours) VALUES (?, ?, ?, ?, ?)";
				$stmt = $conn->prepare($sql);
				$stmt->bind_param("isiis", $personnelId, $name, $TEST_MANAGER_ID, $TEST_STATION_ID, $customShiftHours);
			} elseif ($hasManagerId && $hasName) {
				$sql = "INSERT INTO personnel (personnel_id, name, manager_id, shift_hours) VALUES (?, ?, ?, ?)";
				$stmt = $conn->prepare($sql);
				$stmt->bind_param("isis", $personnelId, $name, $TEST_MANAGER_ID, $customShiftHours);
			} elseif ($hasStationId && $hasName) {
				$sql = "INSERT INTO personnel (personnel_id, name, station_id, shift_hours) VALUES (?, ?, ?, ?)";
				$stmt = $conn->prepare($sql);
				$stmt->bind_param("isis", $personnelId, $name, $TEST_STATION_ID, $customShiftHours);
			} elseif ($hasName) {
				$sql = "INSERT INTO personnel (personnel_id, name, shift_hours) VALUES (?, ?, ?)";
				$stmt = $conn->prepare($sql);
				$stmt->bind_param("iss", $personnelId, $name, $customShiftHours);
			} elseif ($hasManagerId) {
				$sql = "INSERT INTO personnel (personnel_id, manager_id, shift_hours) VALUES (?, ?, ?)";
				$stmt = $conn->prepare($sql);
				$stmt->bind_param("iis", $personnelId, $TEST_MANAGER_ID, $customShiftHours);
			} elseif ($hasStationId) {
				$sql = "INSERT INTO personnel (personnel_id, station_id, shift_hours) VALUES (?, ?, ?)";
				$stmt = $conn->prepare($sql);
				$stmt->bind_param("iis", $personnelId, $TEST_STATION_ID, $customShiftHours);
			} else {
				$sql = "INSERT INTO personnel (personnel_id, shift_hours) VALUES (?, ?)";
				$stmt = $conn->prepare($sql);
				$stmt->bind_param("is", $personnelId, $customShiftHours);
			}
			
			$stmt->execute();
			$affectedRows = $stmt->affected_rows;
			$stmt->close();
			
			// Verification SELECT
			$record = getPersonnelRecord($conn, $personnelId);
			
			if (!$record) {
				return "CASE 2 ERROR: Personnel record was not found after insert.\n\n" .
					"Executed SQL: $sql\n" .
					"Affected rows: $affectedRows\n" .
					"Inserted personnel_id: $personnelId";
			}
			
			$finalShiftHours = $record['shift_hours'] ?? 'NULL';
			
			if ($finalShiftHours === $customShiftHours) {
				return "CASE 2 SUCCESS: Trigger correctly bypassed (did not modify non-empty shift_hours).\n\n" .
					"Executed SQL: $sql\n" .
					"Affected rows: $affectedRows\n" .
					"Inserted personnel_id: $personnelId\n" .
					"Initial shift_hours: $customShiftHours\n" .
					"Final shift_hours: $finalShiftHours (unchanged, trigger did not modify)\n\n" .
					"Final verification SELECT:\n" .
					"personnel_id: " . ($record['personnel_id'] ?? 'NULL') . "\n" .
					"shift_hours: $finalShiftHours\n" .
					"name: " . ($record['name'] ?? 'NULL');
			} else {
				return "CASE 2 ERROR: Trigger incorrectly modified shift_hours value.\n\n" .
					"Executed SQL: $sql\n" .
					"Affected rows: $affectedRows\n" .
					"Inserted personnel_id: $personnelId\n" .
					"Expected shift_hours: $customShiftHours (should remain unchanged)\n" .
					"Actual shift_hours: $finalShiftHours\n\n" .
					"Final verification SELECT:\n" .
					"personnel_id: " . ($record['personnel_id'] ?? 'NULL') . "\n" .
					"shift_hours: $finalShiftHours\n" .
					"name: " . ($record['name'] ?? 'NULL');
			}
		} catch (mysqli_sql_exception $e) {
			$errorMsg = $e->getMessage();
			$errorCode = $e->getCode();
			return "CASE 2 ERROR: " . $errorMsg . "\nError code: " . $errorCode;
		} catch (Exception $e) {
			return "CASE 2 ERROR: " . $e->getMessage();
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
					} elseif (strpos($result, 'ERROR') !== false) {
						$messageType = "error";
					} else {
						$messageType = "info";
					}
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
