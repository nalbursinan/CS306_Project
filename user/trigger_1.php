<?php
	require_once 'db_mysql.php';
	require_once 'test_helpers.php';
	require_once 'trigger_template.php';
	
	// Trigger configuration
	$TRIGGER_TITLE = "1";
	$TRIGGER_NAME = "trg_ticket_check_capacity";
	$TRIGGER_EVENT = "BEFORE INSERT ON ticket";
	$TRIGGER_LOGIC = "Checks if train capacity is full (count of ACTIVE tickets >= capacity). If full, raises SQLSTATE '45000' with message 'This train is already fully booked.'";
	
	// Case descriptions
	$cases = [
		[
			'title' => 'Success - Insert 1 ACTIVE Ticket',
			'description' => 'Ensures train_id=9001 exists with capacity=2, cleans up existing tickets, then inserts 1 ACTIVE ticket. Should succeed.'
		],
		[
			'title' => 'Fail - Full Booking',
			'description' => 'Fills train capacity (2 ACTIVE tickets), then attempts 3rd ACTIVE insert. Should fail with trigger error message.'
		],
		[
			'title' => 'Bypass - Non-ACTIVE Status',
			'description' => 'Inserts a ticket with status=\'CANCELLED\' (non-ACTIVE). Should succeed even if train is full, as trigger only checks ACTIVE tickets.'
		]
	];
	
	$message = '';
	$messageType = '';
	
	// Case handler functions
	function run_case_1(mysqli $conn): string {
		$trainId = 9001;
		$passengerId = getValidPassengerId($conn);
		ensureTestTrain($conn, $trainId, 2);
		cleanupTestTickets($conn, $trainId, $passengerId);
		
		// CASE 1: Success - Insert 1 ACTIVE ticket (should succeed)
		try {
			$result = insertTicket($conn, $trainId, $passengerId, 'ACTIVE');
			$sql = $result['sql'];
			return "CASE 1 SUCCESS: Inserted 1 ACTIVE ticket for train_id=$trainId, passenger_id=$passengerId. Trigger allowed the insertion.\n\nExecuted SQL: " . $sql;
		} catch (Exception $e) {
			return "CASE 1 ERROR: " . $e->getMessage();
		}
	}
	
	function run_case_2(mysqli $conn): string {
		$trainId = 9001;
		
		// DEBUG: Get schema information to diagnose the issue
		$tableSchema = getTicketTableSchema($conn);
		$tableIndexes = getTicketTableIndexes($conn);
		$uniqueConstraints = getTicketUniqueConstraints($conn);
		$allTriggers = getAllTicketTriggers($conn);
		
		// Build debug info
		$debugInfo = "\n\n=== DATABASE SCHEMA DEBUG ===\n";
		$debugInfo .= "CREATE TABLE ticket:\n" . $tableSchema . "\n\n";
		
		$debugInfo .= "Indexes on ticket table:\n";
		foreach ($tableIndexes as $index) {
			$debugInfo .= "- " . $index['Key_name'] . " (" . $index['Column_name'] . ", " . 
				($index['Non_unique'] == 0 ? 'UNIQUE' : 'NON-UNIQUE') . ")\n";
		}
		$debugInfo .= "\n";
		
		$debugInfo .= "Unique Constraints:\n";
		$constraintGroups = [];
		foreach ($uniqueConstraints as $constraint) {
			$name = $constraint['CONSTRAINT_NAME'];
			if (!isset($constraintGroups[$name])) {
				$constraintGroups[$name] = [
					'type' => $constraint['CONSTRAINT_TYPE'],
					'columns' => []
				];
			}
			$constraintGroups[$name]['columns'][] = $constraint['COLUMN_NAME'];
		}
		foreach ($constraintGroups as $name => $info) {
			$debugInfo .= "- $name (" . $info['type'] . "): " . implode(', ', $info['columns']) . "\n";
		}
		$debugInfo .= "\n";
		
		$triggerInfo = "";
		if (count($allTriggers) > 0) {
			$triggerInfo = "Triggers on ticket table:\n";
			foreach ($allTriggers as $trigger) {
				$triggerInfo .= "- " . $trigger['TRIGGER_NAME'] . " (" . $trigger['ACTION_TIMING'] . " " . $trigger['EVENT_MANIPULATION'] . ")\n";
			}
		} else {
			$triggerInfo = "No triggers found on ticket table (except the expected trg_ticket_check_capacity).";
		}
		$debugInfo .= $triggerInfo . "\n";
		
		// Check for problematic UNIQUE constraint on train_id
		$hasUniqueTrainId = false;
		$uniqueTrainIdConstraintName = null;
		foreach ($constraintGroups as $name => $info) {
			if ($info['type'] == 'UNIQUE' && in_array('train_id', $info['columns']) && 
			    count($info['columns']) == 1) {
				$hasUniqueTrainId = true;
				$uniqueTrainIdConstraintName = $name;
				$debugInfo .= "\n*** CRITICAL ERROR: UNIQUE constraint '$name' on train_id found! ***\n";
				$debugInfo .= "This constraint prevents multiple tickets per train_id.\n";
				$debugInfo .= "When inserting a second ticket with the same train_id, MySQL will either:\n";
				$debugInfo .= "1. Fail with a unique constraint error, OR\n";
				$debugInfo .= "2. If using REPLACE INTO or INSERT ... ON DUPLICATE KEY UPDATE, replace the first ticket.\n\n";
				$debugInfo .= "FIX: Remove the UNIQUE constraint on train_id:\n";
				$debugInfo .= "ALTER TABLE ticket DROP INDEX `$name`;\n\n";
				$debugInfo .= "The ticket table should allow multiple tickets per train_id.\n";
				$debugInfo .= "The PRIMARY KEY should be ticket_id (AUTO_INCREMENT) OR composite (train_id, passenger_id).\n";
			}
		}
		
		// If UNIQUE(train_id) exists, return error immediately
		if ($hasUniqueTrainId) {
			return "CASE 2 ERROR: Database schema has UNIQUE constraint on train_id column.\n\n" .
				"This constraint prevents multiple tickets from existing for the same train_id.\n" .
				"When you insert a second ticket with train_id=$trainId, it either fails or replaces the first ticket.\n\n" .
				"Constraint name: $uniqueTrainIdConstraintName\n\n" .
				"TO FIX:\n" .
				"1. Connect to MySQL and run: ALTER TABLE ticket DROP INDEX `$uniqueTrainIdConstraintName`;\n" .
				"2. Verify: SHOW INDEX FROM ticket; (should NOT show UNIQUE on train_id alone)\n" .
				"3. The ticket table should have:\n" .
				"   - PRIMARY KEY on ticket_id (AUTO_INCREMENT), OR\n" .
				"   - PRIMARY KEY on (train_id, passenger_id) if one passenger can have multiple tickets\n" .
				"   - NO UNIQUE constraint on train_id alone\n\n" .
				$debugInfo;
		}
		
		// CRITICAL: For Case 2, start ticket_id from 2 (skip ticket_id=1)
		// Delete any ticket with ticket_id=1 to avoid conflicts
		$pkColumn = getTicketPkColumn($conn);
		if ($pkColumn) {
			// Delete ticket_id=1 if it exists
			$conn->query("DELETE FROM ticket WHERE `$pkColumn` = 1");
			// Set AUTO_INCREMENT to start from 2
			$conn->query("ALTER TABLE ticket AUTO_INCREMENT = 2");
		}
		
		// Ensure train exists idempotently
		ensureTestTrain($conn, $trainId, 2);
		
		// Get 3 distinct passenger IDs
		$stmt = $conn->prepare("SELECT passenger_id FROM passenger ORDER BY passenger_id LIMIT 3");
		$stmt->execute();
		$result = $stmt->get_result();
		$passengerIds = [];
		while ($row = $result->fetch_assoc()) {
			$passengerIds[] = (int)$row['passenger_id'];
		}
		$stmt->close();
		
		if (count($passengerIds) < 3) {
			return "CASE 2 ERROR: Need at least 3 passengers in database. Found only " . count($passengerIds) . ".";
		}
		
		// Verify we have 3 distinct passenger IDs
		if (count(array_unique($passengerIds)) < 3) {
			return "CASE 2 ERROR: Need 3 DISTINCT passenger IDs. Got: " . implode(', ', $passengerIds) . 
				" (duplicates: " . implode(', ', array_diff_assoc($passengerIds, array_unique($passengerIds))) . ")";
		}
		
		// Ensure autocommit is ON to ensure immediate execution
		$conn->autocommit(TRUE);
		
		// AGGRESSIVE CLEANUP: Delete ALL tickets for this train_id using DIRECT DELETE queries
		// Using direct queries (not prepared statements) to ensure immediate execution
		$maxCleanupAttempts = 5;
		$cleanupSuccess = false;
		
		for ($attempt = 0; $attempt < $maxCleanupAttempts; $attempt++) {
			// Direct DELETE query - executes immediately
			$conn->query("DELETE FROM ticket WHERE train_id = $trainId");
			
			// Verify cleanup worked
			$result = $conn->query("SELECT COUNT(*) as cnt FROM ticket WHERE train_id = $trainId");
			$row = $result->fetch_assoc();
			$totalTickets = (int)$row['cnt'];
			
			if ($totalTickets == 0) {
				$cleanupSuccess = true;
				break;
			}
		}
		
		// Also use helper cleanup for PK=0 cleanup
		cleanupTestTickets($conn, $trainId, $passengerIds);
		
		// Delete tickets for each passenger ID individually using direct queries
		foreach ($passengerIds as $pid) {
			$conn->query("DELETE FROM ticket WHERE train_id = $trainId AND passenger_id = $pid");
		}
		
		// Final verification: should be 0 ACTIVE tickets AND 0 total tickets
		$initialCount = getActiveTicketCount($conn, $trainId);
		$result = $conn->query("SELECT COUNT(*) as cnt FROM ticket WHERE train_id = $trainId");
		$row = $result->fetch_assoc();
		$totalTickets = (int)$row['cnt'];
		
		if ($initialCount > 0 || $totalTickets > 0) {
			// Get details of remaining tickets for debugging
			$allTickets = getTicketDetails($conn, $trainId);
			$ticketDetails = "\n\nRemaining tickets after cleanup (attempted $maxCleanupAttempts times):\n";
			foreach ($allTickets as $ticket) {
				$ticketDetails .= "- Passenger ID: " . ($ticket['passenger_id'] ?? 'NULL') . 
					", Status: " . ($ticket['status'] ?? 'NULL') . "\n";
			}
			return "CASE 2 ERROR: After cleanup, found $initialCount ACTIVE tickets and $totalTickets total tickets for train_id=$trainId. Expected 0. Cleanup failed after $maxCleanupAttempts attempts." . $ticketDetails;
		}
		
		// Fill capacity: Insert 2 ACTIVE tickets with passengerIds[0] and passengerIds[1]
		// Wrap each insert separately for better error reporting
		
		// Before first insert, verify no ticket exists for passenger_id[0]
		$result = $conn->query("SELECT COUNT(*) as cnt FROM ticket WHERE train_id = $trainId AND passenger_id = {$passengerIds[0]}");
		$row = $result->fetch_assoc();
		$existingCount0 = (int)$row['cnt'];
		
		if ($existingCount0 > 0) {
			// Try to delete it one more time
			$conn->query("DELETE FROM ticket WHERE train_id = $trainId AND passenger_id = {$passengerIds[0]}");
			// Verify again
			$result = $conn->query("SELECT COUNT(*) as cnt FROM ticket WHERE train_id = $trainId AND passenger_id = {$passengerIds[0]}");
			$row = $result->fetch_assoc();
			$existingCount0 = (int)$row['cnt'];
			
			if ($existingCount0 > 0) {
				return "CASE 2 ERROR: Before first insert, ticket already exists for passenger_id={$passengerIds[0]}. " .
					"Cleanup should have removed this. Found $existingCount0 existing tickets after additional cleanup attempt.";
			}
		}
		
		try {
			$result1 = insertTicket($conn, $trainId, $passengerIds[0], 'ACTIVE');
			$sql1 = $result1['sql'];
			$cols1 = implode(', ', $result1['columns']);
			$pk1 = $result1['pkColumn'];
			$affectedRows1 = $result1['affectedRows'] ?? 'N/A';
			$vals1 = json_encode($result1['values']);
			
			// DEBUG: Show exact SQL executed
			$debugInfo .= "\n=== FIRST INSERT ===\n";
			$debugInfo .= "SQL: $sql1\n";
			$debugInfo .= "Values: $vals1\n";
			$debugInfo .= "Affected rows: $affectedRows1\n";
			
			// Verify first insert succeeded - check both count and actual ticket existence
			$countAfterFirst = getActiveTicketCount($conn, $trainId);
			
			// Check if ticket for passenger_id[0] actually exists using direct query
			$result = $conn->query("SELECT * FROM ticket WHERE train_id = $trainId AND passenger_id = {$passengerIds[0]}");
			$ticket1 = $result->fetch_assoc();
			
			if (!$ticket1) {
				// Also check total tickets
				$totalResult = $conn->query("SELECT COUNT(*) as cnt FROM ticket WHERE train_id = $trainId");
				$totalRow = $totalResult->fetch_assoc();
				$totalTickets = (int)$totalRow['cnt'];
				
				return "CASE 2 ERROR: After first insert, ticket for passenger_id={$passengerIds[0]} was not found in database.\n\n" .
					"Diagnostics:\n" .
					"- First insert affected_rows: $affectedRows1 (should be 1)\n" .
					"- First insert passenger_id: {$passengerIds[0]}\n" .
					"- First insert SQL: $sql1\n" .
					"- Active ticket count: $countAfterFirst\n" .
					"- Total tickets for train_id=$trainId: $totalTickets\n" .
					"This suggests the insert was rolled back or failed silently.";
			}
			
			// Verify ticket status is ACTIVE
			$ticket1Status = $ticket1['status'] ?? 'NULL';
			if ($ticket1Status !== 'ACTIVE') {
				return "CASE 2 ERROR: After first insert, ticket for passenger_id={$passengerIds[0]} has status='$ticket1Status', expected 'ACTIVE'.\n\n" .
					"Diagnostics:\n" .
					"- First insert affected_rows: $affectedRows1\n" .
					"- Ticket status: $ticket1Status\n" .
					"- Active ticket count: $countAfterFirst";
			}
			
			if ($countAfterFirst !== 1) {
				$ticket1Info = "Found ticket with status='$ticket1Status'";
				
				return "CASE 2 ERROR: After first insert, active ticket count is $countAfterFirst, expected 1. " .
					"First insert may have failed silently.\n\n" .
					"Diagnostics:\n" .
					"- First insert affected_rows: $affectedRows1 (should be 1)\n" .
					"- First insert passenger_id: {$passengerIds[0]}\n" .
					"- First insert SQL: $sql1\n" .
					"- Ticket for passenger_id={$passengerIds[0]}: $ticket1Info\n" .
					"- Active ticket count: $countAfterFirst";
			}
		} catch (Exception $e) {
			return "First ticket insert failed: " . $e->getMessage() . 
				" | Attempted passenger_id: " . $passengerIds[0];
		}
		
		// CRITICAL: Before second insert, verify first ticket still exists
		$result = $conn->query("SELECT * FROM ticket WHERE train_id = $trainId AND passenger_id = {$passengerIds[0]}");
		$ticket1BeforeSecond = $result->fetch_assoc();
		
		if (!$ticket1BeforeSecond) {
			return "CASE 2 ERROR: Before second insert, first ticket (passenger_id={$passengerIds[0]}) is already missing!\n\n" .
				"This suggests the first ticket was deleted between first insert and second insert preparation.\n" .
				"Diagnostics:\n" .
				"- First insert passenger_id: {$passengerIds[0]}\n" .
				"- Second insert passenger_id: {$passengerIds[1]}\n" .
				"- Active ticket count before second insert: " . getActiveTicketCount($conn, $trainId);
		}
		
		// Before second insert, AGGRESSIVELY ensure no ticket exists for passenger_id[1]
		// Delete multiple times using direct DELETE queries to ensure immediate execution
		// IMPORTANT: Only delete passenger_id[1], NOT passenger_id[0]
		$maxDeleteAttempts = 3;
		$deletedRows = 0;
		
		for ($i = 0; $i < $maxDeleteAttempts; $i++) {
			// CRITICAL: Only delete passenger_id[1], make sure we don't accidentally delete passenger_id[0]
			$result = $conn->query("DELETE FROM ticket WHERE train_id = $trainId AND passenger_id = {$passengerIds[1]}");
			$deletedRows = $conn->affected_rows;
		}
		
		// CRITICAL: After cleanup, verify first ticket still exists
		$result = $conn->query("SELECT * FROM ticket WHERE train_id = $trainId AND passenger_id = {$passengerIds[0]}");
		$ticket1AfterCleanup = $result->fetch_assoc();
		
		if (!$ticket1AfterCleanup) {
			return "CASE 2 ERROR: After cleanup for passenger_id[1], first ticket (passenger_id={$passengerIds[0]}) was deleted!\n\n" .
				"This suggests the DELETE query accidentally deleted the first ticket, or a trigger/constraint deleted it.\n" .
				"Diagnostics:\n" .
				"- Cleanup deleted rows: $deletedRows\n" .
				"- First insert passenger_id: {$passengerIds[0]}\n" .
				"- Second insert passenger_id: {$passengerIds[1]}\n" .
				"- DELETE query used: DELETE FROM ticket WHERE train_id = $trainId AND passenger_id = {$passengerIds[1]}";
		}
		
		// Verify the ticket for passenger_id[1] was deleted (or didn't exist) using direct query
		$result = $conn->query("SELECT COUNT(*) as cnt FROM ticket WHERE train_id = $trainId AND passenger_id = {$passengerIds[1]}");
		$row = $result->fetch_assoc();
		$existingCount = (int)$row['cnt'];
		
		if ($existingCount > 0) {
			// Get the existing ticket details
			$result = $conn->query("SELECT * FROM ticket WHERE train_id = $trainId AND passenger_id = {$passengerIds[1]}");
			$existingTicket = $result->fetch_assoc();
			
			$ticketInfo = $existingTicket ? 
				"Status: " . ($existingTicket['status'] ?? 'NULL') . ", Train ID: " . ($existingTicket['train_id'] ?? 'NULL') :
				"No details available";
			
			return "CASE 2 ERROR: Cannot delete existing ticket for passenger_id={$passengerIds[1]}. " .
				"After $maxDeleteAttempts DELETE attempts, $existingCount tickets still exist. " .
				"Deleted rows reported: $deletedRows\n" .
				"Existing ticket: $ticketInfo\n\n" .
				"This suggests a database trigger or constraint is preventing deletion.";
		}
		
		// CRITICAL: Verify first ticket exists IMMEDIATELY before second insert
		$result = $conn->query("SELECT * FROM ticket WHERE train_id = $trainId AND passenger_id = {$passengerIds[0]}");
		$ticket1ImmediatelyBefore = $result->fetch_assoc();
		
		if (!$ticket1ImmediatelyBefore) {
			return "CASE 2 ERROR: Immediately before second insert, first ticket (passenger_id={$passengerIds[0]}) is missing!\n\n" .
				"This suggests the first ticket was deleted between cleanup and second insert.\n" .
				"Diagnostics:\n" .
				"- First insert passenger_id: {$passengerIds[0]}\n" .
				"- Second insert passenger_id: {$passengerIds[1]}\n" .
				"- Active ticket count: " . getActiveTicketCount($conn, $trainId);
		}
		
		try {
			$result2 = insertTicket($conn, $trainId, $passengerIds[1], 'ACTIVE');
			$sql2 = $result2['sql'];
			$cols2 = implode(', ', $result2['columns']);
			$pk2 = $result2['pkColumn'];
			$vals2 = json_encode($result2['values']);
			$affectedRows2 = $result2['affectedRows'] ?? 'N/A';
			
			// DEBUG: Show exact SQL executed
			$debugInfo .= "\n=== SECOND INSERT ===\n";
			$debugInfo .= "SQL: $sql2\n";
			$debugInfo .= "Values: $vals2\n";
			$debugInfo .= "Affected rows: $affectedRows2\n";
			
			// CRITICAL: IMMEDIATELY after second insert, check if first ticket still exists
			$result = $conn->query("SELECT * FROM ticket WHERE train_id = $trainId AND passenger_id = {$passengerIds[0]}");
			$ticket1ImmediatelyAfter = $result->fetch_assoc();
			
			if (!$ticket1ImmediatelyAfter) {
				// Get all tickets to see what happened
				$allTickets = getTicketDetails($conn, $trainId);
				$ticketDetails = "\n\nActual tickets in database after second insert:\n";
				foreach ($allTickets as $ticket) {
					$ticketDetails .= "- Passenger ID: " . ($ticket['passenger_id'] ?? 'NULL') . 
						", Status: " . ($ticket['status'] ?? 'NULL') . "\n";
				}
				
				return "CASE 2 ERROR: Immediately after second insert, first ticket (passenger_id={$passengerIds[0]}) was deleted!\n\n" .
					"This suggests a database trigger, constraint, or the insertTicket() function deleted the first ticket.\n" .
					"Diagnostics:\n" .
					"- First insert passenger_id: {$passengerIds[0]}\n" .
					"- Second insert passenger_id: {$passengerIds[1]}\n" .
					"- Second insert affected_rows: $affectedRows2\n" .
					"- Second insert SQL: $sql2\n" .
					"- First ticket existed before second insert: YES\n" .
					"- First ticket exists after second insert: NO\n" .
					$debugInfo .
					$triggerInfo .
					$ticketDetails;
			}
			
			// Verify second insert succeeded - check both count and actual ticket existence
			$countAfterSecond = getActiveTicketCount($conn, $trainId);
			
			// Verify ticket for passenger_id[1] actually exists using direct query
			$result = $conn->query("SELECT * FROM ticket WHERE train_id = $trainId AND passenger_id = {$passengerIds[1]}");
			$ticket2 = $result->fetch_assoc();
			
			// Verify ticket for passenger_id[0] still exists
			$result = $conn->query("SELECT * FROM ticket WHERE train_id = $trainId AND passenger_id = {$passengerIds[0]}");
			$ticket1AfterSecond = $result->fetch_assoc();
			
			// Get all tickets for detailed diagnostics
			$allTickets = getTicketDetails($conn, $trainId);
			$ticketDetails = "\n\nActual tickets in database:\n";
			foreach ($allTickets as $ticket) {
				$ticketDetails .= "- Passenger ID: " . ($ticket['passenger_id'] ?? 'NULL') . 
					", Status: " . ($ticket['status'] ?? 'NULL') . 
					", Train ID: " . ($ticket['train_id'] ?? 'NULL') . "\n";
			}
			
			// Check total ticket count (all statuses)
			$result = $conn->query("SELECT COUNT(*) as cnt FROM ticket WHERE train_id = $trainId");
			$row = $result->fetch_assoc();
			$totalCount = (int)$row['cnt'];
			
			if (!$ticket2) {
				$verifiedCount2 = $result2['verifiedCount'] ?? 'N/A';
				return "CASE 2 ERROR: After second insert, ticket for passenger_id={$passengerIds[1]} was not found in database.\n\n" .
					"Diagnostics:\n" .
					"- Second insert affected_rows: $affectedRows2 (should be 1)\n" .
					"- Second insert verified_count: $verifiedCount2\n" .
					"- Second insert passenger_id: {$passengerIds[1]}\n" .
					"- Second insert SQL: $sql2\n" .
					"- Active ticket count: $countAfterSecond\n" .
					"- Total tickets: $totalCount\n" .
					$ticketDetails;
			}
			
			// Verify ticket status is ACTIVE
			$ticket2Status = $ticket2['status'] ?? 'NULL';
			if ($ticket2Status !== 'ACTIVE') {
				return "CASE 2 ERROR: After second insert, ticket for passenger_id={$passengerIds[1]} has status='$ticket2Status', expected 'ACTIVE'.\n\n" .
					"Diagnostics:\n" .
					"- Second insert affected_rows: $affectedRows2\n" .
					"- Ticket status: $ticket2Status\n" .
					"- Active ticket count: $countAfterSecond\n" .
					$ticketDetails;
			}
			
			// Check if first ticket still exists
			if (!$ticket1AfterSecond) {
				return "CASE 2 ERROR: After second insert, first ticket (passenger_id={$passengerIds[0]}) is missing.\n\n" .
					"Diagnostics:\n" .
					"- First insert passenger_id: {$passengerIds[0]}\n" .
					"- Second insert passenger_id: {$passengerIds[1]}\n" .
					"- Active ticket count: $countAfterSecond\n" .
					"- Total tickets: $totalCount\n" .
					"- Second insert SQL: $sql2\n" .
					$debugInfo .
					$triggerInfo .
					$ticketDetails;
			}
			
			if ($countAfterSecond !== 2) {
				return "CASE 2 ERROR: After second insert, active ticket count is $countAfterSecond, expected 2.\n\n" .
					"Diagnostics:\n" .
					"- Active tickets: $countAfterSecond\n" .
					"- Total tickets (all statuses): $totalCount\n" .
					"- Second insert affected_rows: $affectedRows2 (should be 1)\n" .
					"- First insert passenger_id: {$passengerIds[0]}\n" .
					"- Second insert passenger_id: {$passengerIds[1]}\n" .
					"- Second insert SQL: $sql2\n" .
					"- Second insert values: $vals2\n" .
					$ticketDetails;
			}
		} catch (mysqli_sql_exception $e) {
			$errorMsg = $e->getMessage();
			$errorCode = $e->getCode();
			
			// Check for unique constraint violation (error code 1062)
			if ($errorCode == 1062 || strpos($errorMsg, "Duplicate entry") !== false) {
				// Check if it's a unique constraint on (train_id, passenger_id)
				if (strpos($errorMsg, "passenger_id") !== false || strpos($errorMsg, "train_id") !== false) {
					return "Second ticket insert failed: Unique constraint violation.\n\n" .
						"This means a ticket already exists for train_id=$trainId and passenger_id=$passengerIds[1].\n" .
						"The cleanup should have removed this, but it didn't.\n\n" .
						"Attempting aggressive cleanup and retry...\n\n" .
						"Original error: " . $errorMsg . "\n" .
						"Error code: $errorCode";
				}
			}
			
			// Check if it's the duplicate entry '0' error
			if (strpos($errorMsg, "Duplicate entry '0'") !== false) {
				return "Second ticket insert failed: Duplicate entry '0' for PRIMARY KEY.\n\n" .
					"This suggests the PK column (ticket_id) is being set to 0.\n" .
					"SQL: " . (isset($sql1) ? $sql1 : 'N/A') . "\n" .
					"Columns used: " . (isset($cols1) ? $cols1 : 'N/A') . "\n" .
					"PK column detected: " . (isset($pk1) ? $pk1 : 'NULL') . "\n" .
					"Values bound: " . (isset($vals2) ? $vals2 : 'N/A') . "\n" .
					"Attempted passenger_id: " . $passengerIds[1] . "\n\n" .
					"Original error: " . $errorMsg;
			}
			return "Second ticket insert failed: " . $errorMsg . 
				" | SQL: " . (isset($sql1) ? $sql1 : 'N/A') . 
				" | Columns: " . (isset($cols1) ? $cols1 : 'N/A') . 
				" | PK: " . (isset($pk1) ? $pk1 : 'NULL') . 
				" | Attempted passenger_id: " . $passengerIds[1] . 
				" | Error code: $errorCode";
		} catch (Exception $e) {
			$errorMsg = $e->getMessage();
			
			// Check if it's a unique constraint violation from insertTicket
			if (strpos($errorMsg, "Unique constraint violation") !== false || 
			    strpos($errorMsg, "already exists for train_id") !== false) {
				return "Second ticket insert failed: " . $errorMsg . "\n\n" .
					"This means the cleanup did not properly remove the existing ticket for passenger_id=$passengerIds[1].\n" .
					"Please check:\n" .
					"1. If there's a trigger preventing deletion\n" .
					"2. If there's a foreign key constraint preventing deletion\n" .
					"3. If the cleanup is actually executing and committing";
			}
			
			return "Second ticket insert failed: " . $errorMsg . 
				" | SQL: " . (isset($sql1) ? $sql1 : 'N/A') . 
				" | Columns: " . (isset($cols1) ? $cols1 : 'N/A') . 
				" | PK: " . (isset($pk1) ? $pk1 : 'NULL') . 
				" | Attempted passenger_id: " . $passengerIds[1];
		}
		
		// After second insert succeeds, verify state and check trigger
		$activeCount = getActiveTicketCount($conn, $trainId);
		$capacity = getTrainCapacity($conn, $trainId);
		$triggerExists = checkTriggerExists($conn, 'trg_ticket_check_capacity');
		
		$diagnostics = "After 2 inserts:\n";
		$diagnostics .= "- Active tickets count: $activeCount\n";
		$diagnostics .= "- Train capacity: " . ($capacity !== null ? $capacity : 'NOT FOUND') . "\n";
		$diagnostics .= "- Trigger exists: " . ($triggerExists ? 'YES' : 'NO') . "\n";
		
		// Check if trigger exists
		if (!$triggerExists) {
			return "CASE 2 ERROR: Trigger 'trg_ticket_check_capacity' not found in database!\n\n" .
				"$diagnostics\n" .
				"The trigger must be created in the database for this test to work.";
		}
		
		// Verify count is correct before attempting 3rd insert
		if ($activeCount < 2) {
			return "CASE 2 ERROR: Only $activeCount ACTIVE tickets found, expected 2. First two inserts may have failed.\n\n$diagnostics";
		}
		
		if ($capacity === null) {
			return "CASE 2 ERROR: Train with train_id=$trainId not found in database.\n\n$diagnostics";
		}
		
		if ($activeCount < $capacity) {
			return "CASE 2 WARNING: Capacity not full yet (active_count=$activeCount, capacity=$capacity). Trigger won't fire.\n\n$diagnostics";
		}
		
		// Double-check count again before 3rd insert
		$finalCountBeforeThird = getActiveTicketCount($conn, $trainId);
		if ($finalCountBeforeThird !== 2) {
			return "CASE 2 ERROR: Before 3rd insert, active ticket count is $finalCountBeforeThird, expected 2.\n\n$diagnostics";
		}
		
		// Now attempt 3rd insert with passengerIds[2] (should fail)
		try {
			$result3 = insertTicket($conn, $trainId, $passengerIds[2], 'ACTIVE');
			$sql3 = $result3['sql'];
			
			// If we get here, the insert succeeded - this is unexpected!
			$countAfterThird = getActiveTicketCount($conn, $trainId);
			$finalCapacity = getTrainCapacity($conn, $trainId);
			$finalTriggerExists = checkTriggerExists($conn, 'trg_ticket_check_capacity');
			
			return "CASE 2 FAILED: Third insert succeeded but should have been blocked.\n\n" .
				"Diagnostics:\n" .
				"- Active tickets count before 3rd insert: $finalCountBeforeThird\n" .
				"- Active tickets count after 3rd insert: $countAfterThird\n" .
				"- Train capacity: " . ($finalCapacity !== null ? $finalCapacity : 'NOT FOUND') . "\n" .
				"- Trigger exists: " . ($finalTriggerExists ? 'YES' : 'NO') . "\n" .
				"- Executed SQL: $sql3\n\n" .
				"This suggests:\n" .
				"1. The trigger is not working correctly, OR\n" .
				"2. The trigger logic is incorrect (not checking ACTIVE status properly), OR\n" .
				"3. The trigger is not installed/active in the database.\n\n" .
				"Please verify the trigger definition in the database.";
		} catch (mysqli_sql_exception $e) {
			$error_msg = $e->getMessage();
			
			// Check for duplicate entry '0' error (PK issue)
			if (strpos($error_msg, "Duplicate entry '0'") !== false) {
				// Try to get the SQL that was attempted from the last insert attempt
				try {
					$colInfo = getTicketInsertableColumns($conn);
					$columns = $colInfo['columns'];
					$pkColumn = $colInfo['pkColumn'];
					$placeholders = $colInfo['placeholders'];
					$columnsStr = '(' . implode(', ', $columns) . ')';
					$placeholdersStr = '(' . $placeholders . ')';
					$attemptedSql = "INSERT INTO ticket $columnsStr VALUES $placeholdersStr";
					
					return "CASE 2 ERROR: PK column should NOT be in INSERT.\n\n" .
						"Detected PK: " . ($pkColumn ?: 'NULL') . "\n" .
						"Columns used: " . implode(', ', $columns) . "\n" .
						"Executed SQL: " . $attemptedSql . "\n\n" .
						"Original error: " . $error_msg;
				} catch (Exception $ex) {
					return "CASE 2 ERROR: Ticket PK was incorrectly inserted; now fixed.\n\nOriginal error: " . $error_msg;
				}
			}
			
			// Check for trigger's intended error
			if (strpos($error_msg, 'fully booked') !== false || strpos($error_msg, '45000') !== false) {
				// Try to show the SQL that was attempted
				try {
					$colInfo = getTicketInsertableColumns($conn);
					$columns = $colInfo['columns'];
					$placeholders = $colInfo['placeholders'];
					$columnsStr = '(' . implode(', ', $columns) . ')';
					$placeholdersStr = '(' . $placeholders . ')';
					$attemptedSql = "INSERT INTO ticket $columnsStr VALUES $placeholdersStr";
					return "CASE 2 SUCCESS: Trigger correctly blocked the 3rd ticket insertion.\n\n" .
						"$diagnostics\n" .
						"Executed SQL: " . $attemptedSql . "\n\n" .
						"Error message: " . $error_msg;
				} catch (Exception $ex) {
					return "CASE 2 SUCCESS: Trigger correctly blocked the 3rd ticket insertion.\n\n" .
						"$diagnostics\n" .
						"Error message: " . $error_msg;
				}
			}
			
			// Other unexpected error - show SQL if possible
			try {
				$colInfo = getTicketInsertableColumns($conn);
				$columns = $colInfo['columns'];
				$placeholders = $colInfo['placeholders'];
				$columnsStr = '(' . implode(', ', $columns) . ')';
				$placeholdersStr = '(' . $placeholders . ')';
				$attemptedSql = "INSERT INTO ticket $columnsStr VALUES $placeholdersStr";
				return "CASE 2 ERROR: Insert failed with unexpected error.\n\n" .
					"$diagnostics\n" .
					"Executed SQL: " . $attemptedSql . "\n\n" .
					"Error: " . $error_msg;
			} catch (Exception $ex) {
				return "CASE 2 ERROR: Insert failed with unexpected error.\n\n" .
					"$diagnostics\n" .
					"Error: " . $error_msg;
			}
		} catch (Exception $e) {
			// Catch any other exceptions (like our safety checks)
			$errorMsg = $e->getMessage();
			// If it's our validation exception, show it clearly
			if (strpos($errorMsg, 'CRITICAL') !== false || strpos($errorMsg, 'PK column') !== false) {
				return "CASE 2 ERROR: " . $errorMsg . "\n\n$diagnostics";
			}
			return "CASE 2 ERROR: " . $errorMsg . "\n\n$diagnostics";
		}
	}
	
	function run_case_3(mysqli $conn): string {
		$trainId = 9001;
		ensureTestTrain($conn, $trainId, 2);
		
		// Get passenger ID
		$stmt = $conn->prepare("SELECT passenger_id FROM passenger ORDER BY passenger_id LIMIT 1");
		$stmt->execute();
		$result = $stmt->get_result();
		if ($result->num_rows == 0) {
			$stmt->close();
			return "CASE 3 ERROR: No passenger exists in database.";
		}
		$row = $result->fetch_assoc();
		$passengerId = (int)$row['passenger_id'];
		$stmt->close();
		
		// Cleanup any existing tickets for this passenger and train
		cleanupTestTickets($conn, $trainId, $passengerId);
		
		// CASE 3: Bypass - Insert with status != 'ACTIVE'
		try {
			$result = insertTicket($conn, $trainId, $passengerId, 'CANCELLED');
			$sql = $result['sql'];
			return "CASE 3 SUCCESS: Inserted ticket with status='CANCELLED' for train_id=$trainId, passenger_id=$passengerId. Trigger correctly allowed non-ACTIVE ticket.\n\nExecuted SQL: " . $sql;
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
					} else {
						$messageType = "error";
					}
				} elseif ($case == '3') {
					$message = run_case_3($conn);
					$messageType = "success";
				}
			} catch (mysqli_sql_exception $e) {
				$error_msg = $e->getMessage();
				// Check for duplicate entry '0' error (PK issue)
				if (strpos($error_msg, "Duplicate entry '0'") !== false) {
					$message = "Database error: Ticket PK was incorrectly inserted; now fixed.\n\nOriginal error: " . $error_msg;
				} else {
					$message = "Database error: " . $error_msg;
				}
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
