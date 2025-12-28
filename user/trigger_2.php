<?php
	require_once 'db_mysql.php';
	require_once 'test_helpers.php';
	require_once 'trigger_template.php';
	
	// Trigger configuration
	$TRIGGER_TITLE = "2";
	$TRIGGER_NAME = "trg_ticket_status_lock";
	$TRIGGER_EVENT = "BEFORE UPDATE ON ticket";
	$TRIGGER_LOGIC = "If OLD.status IN ('CANCELLED','USED','EXPIRED') AND NEW.status='ACTIVE', then raises SQLSTATE '45000' with message 'Ticket status cannot be changed back to ACTIVE once it is CANCELLED, USED, or EXPIRED.'";
	
	// Case descriptions
	$cases = [
		[
			'title' => 'Success - ACTIVE → USED',
			'description' => 'Updates ticket status from ACTIVE to USED. Should succeed as this is a valid status transition.'
		],
		[
			'title' => 'Fail - CANCELLED → ACTIVE',
			'description' => 'First sets status to CANCELLED, then attempts to change it back to ACTIVE. Should fail with trigger error message.'
		],
		[
			'title' => 'Success - USED → EXPIRED',
			'description' => 'Updates ticket status from USED to EXPIRED. Should succeed as this is a valid status transition.'
		]
	];
	
	$message = '';
	$messageType = '';
	
	// Test constants (Approach B - deterministic)
	$TEST_TICKET_ID = 9101;
	$TEST_TRAIN_ID = 9200;
	$TEST_PASSENGER_ID = 5001;
	$TEST_TRAIN_CAPACITY = 999;
	
	/**
	 * Ensure test train exists with large capacity (to avoid Trigger 1)
	 * @param mysqli $conn Database connection
	 * @return void
	 */
	function ensureTrigger2TestTrain(mysqli $conn): void {
		global $TEST_TRAIN_ID, $TEST_TRAIN_CAPACITY;
		
		// Check if train exists
		$stmt = $conn->prepare("SELECT train_id FROM train WHERE train_id = ?");
		$stmt->bind_param("i", $TEST_TRAIN_ID);
		$stmt->execute();
		$result = $stmt->get_result();
		$exists = $result->fetch_assoc();
		$stmt->close();
		
		if (!$exists) {
			// Create train with large capacity
			$insertStmt = $conn->prepare("INSERT INTO train (train_id, capacity) VALUES (?, ?)");
			$insertStmt->bind_param("ii", $TEST_TRAIN_ID, $TEST_TRAIN_CAPACITY);
			$insertStmt->execute();
			$insertStmt->close();
		} else {
			// Update capacity to ensure it's large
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
		
		// Check if passenger exists
		$stmt = $conn->prepare("SELECT passenger_id FROM passenger WHERE passenger_id = ?");
		$stmt->bind_param("i", $TEST_PASSENGER_ID);
		$stmt->execute();
		$result = $stmt->get_result();
		$exists = $result->fetch_assoc();
		$stmt->close();
		
		if (!$exists) {
			// Get passenger table structure to find required columns
			$colStmt = $conn->query("SHOW COLUMNS FROM passenger");
			$hasName = false;
			$hasEmail = false;
			$hasPhone = false;
			
			while ($col = $colStmt->fetch_assoc()) {
				$field = strtolower($col['Field']);
				if ($field === 'name' || $field === 'full_name' || $field === 'passenger_name') {
					$hasName = true;
				}
				if ($field === 'email') {
					$hasEmail = true;
				}
				if ($field === 'phone' || $field === 'phone_number') {
					$hasPhone = true;
				}
			}
			
			// Try different insert strategies based on available columns
			try {
				if ($hasName) {
					$insertStmt = $conn->prepare("INSERT INTO passenger (passenger_id, name) VALUES (?, 'Test Passenger 5001')");
					$insertStmt->bind_param("i", $TEST_PASSENGER_ID);
					$insertStmt->execute();
					$insertStmt->close();
				} else {
					// Try with just passenger_id (if it's the only required field)
					$insertStmt = $conn->prepare("INSERT INTO passenger (passenger_id) VALUES (?)");
					$insertStmt->bind_param("i", $TEST_PASSENGER_ID);
					$insertStmt->execute();
					$insertStmt->close();
				}
			} catch (Exception $e) {
				// If that fails, try INSERT ... ON DUPLICATE KEY UPDATE or use existing passenger
				// Actually, let's just use an existing passenger if available
				$fallbackStmt = $conn->query("SELECT passenger_id FROM passenger LIMIT 1");
				$fallbackRow = $fallbackStmt->fetch_assoc();
				if ($fallbackRow) {
					// Use existing passenger ID instead
					$GLOBALS['TEST_PASSENGER_ID'] = (int)$fallbackRow['passenger_id'];
				} else {
					throw new Exception("Cannot create test passenger and no existing passengers found: " . $e->getMessage());
				}
			}
		}
	}
	
	/**
	 * Setup test ticket: cleanup and create with specified status
	 * Uses direct INSERT to avoid Trigger 1 (capacity check)
	 * @param mysqli $conn Database connection
	 * @param string $status Desired status
	 * @return void
	 */
	function setupTestTicket(mysqli $conn, string $status): void {
		global $TEST_TICKET_ID, $TEST_TRAIN_ID, $TEST_PASSENGER_ID;
		
		// Ensure train and passenger exist
		ensureTrigger2TestTrain($conn);
		ensureTestPassenger($conn);
		
		// Cleanup: Delete ONLY this test ticket
		$deleteStmt = $conn->prepare("DELETE FROM ticket WHERE ticket_id = ?");
		$deleteStmt->bind_param("i", $TEST_TICKET_ID);
		$deleteStmt->execute();
		$deleteStmt->close();
		
		// Create test ticket with direct INSERT (minimal columns to avoid Trigger 1)
		// Use only ticket_id, train_id, passenger_id, status
		$isAutoIncrement = isTicketIdAutoIncrement($conn);
		
		if ($isAutoIncrement) {
			// If AUTO_INCREMENT, try to insert with explicit ticket_id
			// Some MySQL versions allow this
			try {
				$insertStmt = $conn->prepare("INSERT INTO ticket (ticket_id, train_id, passenger_id, status) VALUES (?, ?, ?, ?)");
				$insertStmt->bind_param("iiis", $TEST_TICKET_ID, $TEST_TRAIN_ID, $TEST_PASSENGER_ID, $status);
				$insertStmt->execute();
				$insertStmt->close();
			} catch (Exception $e) {
				// If explicit ticket_id fails, insert without it and accept whatever ID we get
				$insertStmt = $conn->prepare("INSERT INTO ticket (train_id, passenger_id, status) VALUES (?, ?, ?)");
				$insertStmt->bind_param("iis", $TEST_TRAIN_ID, $TEST_PASSENGER_ID, $status);
				$insertStmt->execute();
				$insertStmt->close();
			}
		} else {
			// Not AUTO_INCREMENT, we can set ticket_id directly
			$insertStmt = $conn->prepare("INSERT INTO ticket (ticket_id, train_id, passenger_id, status) VALUES (?, ?, ?, ?)");
			$insertStmt->bind_param("iiis", $TEST_TICKET_ID, $TEST_TRAIN_ID, $TEST_PASSENGER_ID, $status);
			$insertStmt->execute();
			$insertStmt->close();
		}
	}
	
	/**
	 * Get current ticket status
	 * @param mysqli $conn Database connection
	 * @param int $ticketId Ticket ID
	 * @return string|null Current status or null if ticket doesn't exist
	 */
	function getTicketStatus(mysqli $conn, int $ticketId): ?string {
		$stmt = $conn->prepare("SELECT status FROM ticket WHERE ticket_id = ?");
		$stmt->bind_param("i", $ticketId);
		$stmt->execute();
		$result = $stmt->get_result();
		$row = $result->fetch_assoc();
		$stmt->close();
		
		return $row ? $row['status'] : null;
	}
	
	// Case handler functions
	function run_case_1(mysqli $conn): string {
		global $TEST_TICKET_ID;
		
		// Setup test ticket with status='ACTIVE'
		setupTestTicket($conn, 'ACTIVE');
		
		// Get initial status
		$initialStatus = getTicketStatus($conn, $TEST_TICKET_ID);
		
		// CASE 1: Success - ACTIVE → USED
		try {
			$stmt = $conn->prepare("UPDATE ticket SET status='USED' WHERE ticket_id=?");
			$stmt->bind_param("i", $TEST_TICKET_ID);
			$stmt->execute();
			$affectedRows = $stmt->affected_rows;
			$stmt->close();
			
			// Get final status
			$finalStatus = getTicketStatus($conn, $TEST_TICKET_ID);
			
			return "CASE 1 SUCCESS: Updated ticket status from ACTIVE to USED.\n\n" .
				"Executed SQL: UPDATE ticket SET status='USED' WHERE ticket_id=$TEST_TICKET_ID\n" .
				"Affected rows: $affectedRows\n" .
				"Initial status: $initialStatus\n" .
				"Final status: $finalStatus";
		} catch (mysqli_sql_exception $e) {
			$errorMsg = $e->getMessage();
			$finalStatus = getTicketStatus($conn, $TEST_TICKET_ID);
			return "CASE 1 ERROR: " . $errorMsg . "\n\nFinal status: " . ($finalStatus ?? 'NULL');
		} catch (Exception $e) {
			$finalStatus = getTicketStatus($conn, $TEST_TICKET_ID);
			return "CASE 1 ERROR: " . $e->getMessage() . "\n\nFinal status: " . ($finalStatus ?? 'NULL');
		}
	}
	
	function run_case_2(mysqli $conn): string {
		global $TEST_TICKET_ID;
		
		// Setup test ticket with status='ACTIVE'
		setupTestTicket($conn, 'ACTIVE');
		
		// First, set status to CANCELLED
		try {
			$stmt1 = $conn->prepare("UPDATE ticket SET status='CANCELLED' WHERE ticket_id=?");
			$stmt1->bind_param("i", $TEST_TICKET_ID);
			$stmt1->execute();
			$stmt1->close();
			
			// Verify status is CANCELLED
			$statusAfterCancel = getTicketStatus($conn, $TEST_TICKET_ID);
			
			// Now attempt to change back to ACTIVE (should fail with Trigger 2)
			try {
				$stmt2 = $conn->prepare("UPDATE ticket SET status='ACTIVE' WHERE ticket_id=?");
				$stmt2->bind_param("i", $TEST_TICKET_ID);
				$stmt2->execute();
				$stmt2->close();
				
				// If we get here, the update succeeded (unexpected!)
				$finalStatus = getTicketStatus($conn, $TEST_TICKET_ID);
				return "CASE 2 FAILED: Update succeeded but should have been blocked by trigger.\n\n" .
					"Executed SQL: UPDATE ticket SET status='ACTIVE' WHERE ticket_id=$TEST_TICKET_ID\n" .
					"Status after CANCELLED: $statusAfterCancel\n" .
					"Final status: $finalStatus\n\n" .
					"The trigger should have prevented changing status from CANCELLED back to ACTIVE.";
			} catch (mysqli_sql_exception $e) {
				$errorMsg = $e->getMessage();
				$errorCode = $e->getCode();
				$finalStatus = getTicketStatus($conn, $TEST_TICKET_ID);
				
				// Check if it's the expected Trigger 2 error (not Trigger 1)
				if (strpos($errorMsg, 'Ticket status cannot be changed back to ACTIVE') !== false || 
				    strpos($errorMsg, '45000') !== false) {
					// Make sure it's NOT the Trigger 1 message
					if (strpos($errorMsg, 'fully booked') === false) {
						return "CASE 2 SUCCESS: Trigger correctly blocked the status change.\n\n" .
							"Executed SQL: UPDATE ticket SET status='ACTIVE' WHERE ticket_id=$TEST_TICKET_ID\n" .
							"Status after CANCELLED: $statusAfterCancel\n" .
							"Final status: $finalStatus\n" .
							"Error code: $errorCode\n" .
							"Error message: " . $errorMsg;
					} else {
						return "CASE 2 ERROR: Wrong trigger fired! Got Trigger 1 message instead of Trigger 2.\n\n" .
							"Executed SQL: UPDATE ticket SET status='ACTIVE' WHERE ticket_id=$TEST_TICKET_ID\n" .
							"Status after CANCELLED: $statusAfterCancel\n" .
							"Final status: $finalStatus\n" .
							"Error code: $errorCode\n" .
							"Error message: " . $errorMsg;
					}
				} else {
					return "CASE 2 ERROR: Unexpected error occurred.\n\n" .
						"Executed SQL: UPDATE ticket SET status='ACTIVE' WHERE ticket_id=$TEST_TICKET_ID\n" .
						"Status after CANCELLED: $statusAfterCancel\n" .
						"Final status: $finalStatus\n" .
						"Error code: $errorCode\n" .
						"Error message: " . $errorMsg;
				}
			}
		} catch (Exception $e) {
			$finalStatus = getTicketStatus($conn, $TEST_TICKET_ID);
			return "CASE 2 ERROR: Failed to set initial CANCELLED status: " . $e->getMessage() . "\n\nFinal status: " . ($finalStatus ?? 'NULL');
		}
	}
	
	function run_case_3(mysqli $conn): string {
		global $TEST_TICKET_ID;
		
		// Setup test ticket with status='USED'
		setupTestTicket($conn, 'USED');
		
		// Get initial status
		$initialStatus = getTicketStatus($conn, $TEST_TICKET_ID);
		
		// CASE 3: Success - USED → EXPIRED
		try {
			$stmt = $conn->prepare("UPDATE ticket SET status='EXPIRED' WHERE ticket_id=?");
			$stmt->bind_param("i", $TEST_TICKET_ID);
			$stmt->execute();
			$affectedRows = $stmt->affected_rows;
			$stmt->close();
			
			// Get final status
			$finalStatus = getTicketStatus($conn, $TEST_TICKET_ID);
			
			return "CASE 3 SUCCESS: Updated ticket status from USED to EXPIRED.\n\n" .
				"Executed SQL: UPDATE ticket SET status='EXPIRED' WHERE ticket_id=$TEST_TICKET_ID\n" .
				"Affected rows: $affectedRows\n" .
				"Initial status: $initialStatus\n" .
				"Final status: $finalStatus";
		} catch (mysqli_sql_exception $e) {
			$errorMsg = $e->getMessage();
			$finalStatus = getTicketStatus($conn, $TEST_TICKET_ID);
			return "CASE 3 ERROR: " . $errorMsg . "\n\nFinal status: " . ($finalStatus ?? 'NULL');
		} catch (Exception $e) {
			$finalStatus = getTicketStatus($conn, $TEST_TICKET_ID);
			return "CASE 3 ERROR: " . $e->getMessage() . "\n\nFinal status: " . ($finalStatus ?? 'NULL');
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
					} else {
						$messageType = "error";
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
	
	// Render the page using template
	renderTriggerPage($TRIGGER_TITLE, $TRIGGER_NAME, $TRIGGER_EVENT, $TRIGGER_LOGIC, $cases, $message, $messageType);
?>
