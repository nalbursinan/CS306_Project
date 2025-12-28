<?php
	// Enable mysqli exceptions
	mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
	
	/**
	 * Get the primary key column name for the ticket table
	 * @param mysqli $conn Database connection
	 * @return string|null Primary key column name or null if not found
	 */
	function getTicketPkColumn(mysqli $conn): ?string {
		$stmt = $conn->prepare("
			SELECT k.COLUMN_NAME
			FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS t
			JOIN INFORMATION_SCHEMA.KEY_COLUMN_USAGE k
				ON t.CONSTRAINT_NAME = k.CONSTRAINT_NAME
				AND t.TABLE_SCHEMA = k.TABLE_SCHEMA
				AND t.TABLE_NAME = k.TABLE_NAME
			WHERE t.TABLE_SCHEMA = DATABASE()
				AND t.TABLE_NAME = 'ticket'
				AND t.CONSTRAINT_TYPE = 'PRIMARY KEY'
			LIMIT 1
		");
		$stmt->execute();
		$result = $stmt->get_result();
		$stmt->close();
		
		if ($result->num_rows > 0) {
			$row = $result->fetch_assoc();
			return $row['COLUMN_NAME'];
		}
		return null;
	}
	
	/**
	 * Verify ticket table structure
	 * @param mysqli $conn Database connection
	 * @return array ['pkColumn' => ..., 'allColumns' => [...], 'autoIncrementColumns' => [...]]
	 */
	function verifyTicketTableStructure(mysqli $conn): array {
		$pkColumn = getTicketPkColumn($conn);
		
		$stmt = $conn->prepare("
			SELECT COLUMN_NAME, EXTRA
			FROM INFORMATION_SCHEMA.COLUMNS
			WHERE TABLE_SCHEMA = DATABASE()
				AND TABLE_NAME = 'ticket'
			ORDER BY ORDINAL_POSITION
		");
		$stmt->execute();
		$result = $stmt->get_result();
		
		$allColumns = [];
		$autoIncrementColumns = [];
		
		while ($row = $result->fetch_assoc()) {
			$colName = $row['COLUMN_NAME'];
			$extra = strtolower($row['EXTRA'] ?? '');
			$allColumns[] = $colName;
			
			if (strpos($extra, 'auto_increment') !== false) {
				$autoIncrementColumns[] = $colName;
			}
		}
		$stmt->close();
		
		return [
			'pkColumn' => $pkColumn,
			'allColumns' => $allColumns,
			'autoIncrementColumns' => $autoIncrementColumns
		];
	}
	
	/**
	 * Get insertable columns for ticket table (excluding PK and auto-increment)
	 * Uses explicit whitelist approach for safety
	 * @param mysqli $conn Database connection
	 * @return array ['columns' => [...], 'placeholders' => '...', 'bindtypes' => '...', 'values' => [...], 'pkColumn' => '...']
	 */
	function getTicketInsertableColumns(mysqli $conn): array {
		$pkColumn = getTicketPkColumn($conn);
		$tableInfo = verifyTicketTableStructure($conn);
		$autoIncrementColumns = $tableInfo['autoIncrementColumns'];
		
		// EXPLICIT WHITELIST: Always include these core columns
		$allowedColumns = ['train_id', 'passenger_id', 'status'];
		$columns = [];
		$placeholders = [];
		$bindTypes = [];
		$values = [];
		
		// Get all columns for ticket table
		$stmt = $conn->prepare("
			SELECT COLUMN_NAME, DATA_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA
			FROM INFORMATION_SCHEMA.COLUMNS
			WHERE TABLE_SCHEMA = DATABASE()
				AND TABLE_NAME = 'ticket'
			ORDER BY ORDINAL_POSITION
		");
		$stmt->execute();
		$result = $stmt->get_result();
		$stmt->close();
		
		// First, add core columns (train_id, passenger_id, status) - these are always allowed
		$columnData = [];
		while ($row = $result->fetch_assoc()) {
			$colName = $row['COLUMN_NAME'];
			$dataType = strtolower($row['DATA_TYPE']);
			$isNullable = $row['IS_NULLABLE'] === 'YES';
			$hasDefault = $row['COLUMN_DEFAULT'] !== null;
			$extra = strtolower($row['EXTRA'] ?? '');
			
			$columnData[$colName] = [
				'dataType' => $dataType,
				'isNullable' => $isNullable,
				'hasDefault' => $hasDefault,
				'extra' => $extra
			];
		}
		
		// Add core columns first (train_id, passenger_id, status)
		foreach ($allowedColumns as $colName) {
			if (isset($columnData[$colName])) {
				$data = $columnData[$colName];
				$columns[] = $colName;
				$placeholders[] = '?';
				
				if (strpos($data['dataType'], 'int') !== false) {
					$bindTypes[] = 'i';
					$values[] = 1;  // Will be overridden
				} else {
					$bindTypes[] = 's';
					$values[] = 'TEST';  // Will be overridden
				}
			}
		}
		
		// Add other required NOT NULL columns (but NOT PK, NOT auto_increment)
		foreach ($columnData as $colName => $data) {
			// Skip if already added (core columns)
			if (in_array($colName, $allowedColumns)) {
				continue;
			}
			
			// Skip PK column
			if ($colName === $pkColumn) {
				continue;
			}
			
			// Skip auto-increment columns
			if (in_array($colName, $autoIncrementColumns)) {
				continue;
			}
			
			// Only include if NOT NULL and has no default
			if (!$data['isNullable'] && !$data['hasDefault']) {
				$columns[] = $colName;
				$placeholders[] = '?';
				
				if (strpos($data['dataType'], 'int') !== false) {
					$bindTypes[] = 'i';
					$values[] = 1;
				} elseif (strpos($data['dataType'], 'decimal') !== false || strpos($data['dataType'], 'float') !== false || strpos($data['dataType'], 'double') !== false) {
					$bindTypes[] = 'd';
					$values[] = 1.0;
				} elseif (strpos($data['dataType'], 'date') !== false || strpos($data['dataType'], 'time') !== false || strpos($data['dataType'], 'timestamp') !== false) {
					$bindTypes[] = 's';
					$values[] = date('Y-m-d H:i:s');
				} else {
					$bindTypes[] = 's';
					$values[] = 'TEST';
				}
			}
		}
		
		// FINAL SAFETY FILTER: Explicitly remove PK column if it somehow got included
		$columns = array_values(array_filter($columns, function($col) use ($pkColumn) { 
			return $col !== $pkColumn && $col !== null && $col !== ''; 
		}));
		
		// Rebuild arrays to match filtered columns
		$columnMap = [];
		foreach ($columns as $idx => $col) {
			if (isset($placeholders[$idx]) && isset($bindTypes[$idx]) && isset($values[$idx])) {
				$columnMap[$col] = [
					'placeholder' => $placeholders[$idx],
					'bindtype' => $bindTypes[$idx],
					'value' => $values[$idx]
				];
			}
		}
		
		// Rebuild in correct order: core columns first, then others
		$orderedColumns = [];
		$orderedPlaceholders = [];
		$orderedBindTypes = [];
		$orderedValues = [];
		
		// Add core columns first in order: train_id, passenger_id, status
		foreach ($allowedColumns as $coreCol) {
			if (isset($columnMap[$coreCol])) {
				$orderedColumns[] = $coreCol;
				$orderedPlaceholders[] = $columnMap[$coreCol]['placeholder'];
				$orderedBindTypes[] = $columnMap[$coreCol]['bindtype'];
				$orderedValues[] = $columnMap[$coreCol]['value'];
			}
		}
		
		// Add other columns (not in allowedColumns)
		foreach ($columns as $col) {
			if (!in_array($col, $allowedColumns) && isset($columnMap[$col])) {
				$orderedColumns[] = $col;
				$orderedPlaceholders[] = $columnMap[$col]['placeholder'];
				$orderedBindTypes[] = $columnMap[$col]['bindtype'];
				$orderedValues[] = $columnMap[$col]['value'];
			}
		}
		
		// CRITICAL VALIDATION: If PK column exists and is in columns, throw exception
		if ($pkColumn && in_array($pkColumn, $orderedColumns)) {
			throw new Exception("CRITICAL: PK column '$pkColumn' was included in insertable columns! This should never happen. Columns: " . implode(', ', $orderedColumns) . " | PK detected: " . ($pkColumn ?: 'NULL'));
		}
		
		// Validate array lengths match
		if (count($orderedColumns) !== count($orderedPlaceholders) || 
			count($orderedColumns) !== count($orderedBindTypes) || 
			count($orderedColumns) !== count($orderedValues)) {
			throw new Exception("CRITICAL: Array length mismatch in getTicketInsertableColumns. Columns: " . count($orderedColumns) . ", Placeholders: " . count($orderedPlaceholders) . ", BindTypes: " . count($orderedBindTypes) . ", Values: " . count($orderedValues));
		}
		
		return [
			'columns' => $orderedColumns,
			'placeholders' => implode(', ', $orderedPlaceholders),
			'bindtypes' => implode('', $orderedBindTypes),
			'values' => $orderedValues,
			'pkColumn' => $pkColumn
		];
	}
	
	/**
	 * Get a valid passenger_id from the passenger table
	 * @param mysqli $conn Database connection
	 * @return int Valid passenger_id
	 * @throws Exception if no passenger exists
	 */
	function getValidPassengerId(mysqli $conn): int {
		$stmt = $conn->prepare("SELECT passenger_id FROM passenger ORDER BY passenger_id ASC LIMIT 1");
		$stmt->execute();
		$result = $stmt->get_result();
		$stmt->close();
		
		if ($result->num_rows == 0) {
			throw new Exception("No passenger exists; please insert at least one passenger row.");
		}
		
		$row = $result->fetch_assoc();
		return (int)$row['passenger_id'];
	}
	
	/**
	 * Ensure test train exists with specified capacity
	 * Idempotent: can be called multiple times safely
	 * @param mysqli $conn Database connection
	 * @param int $trainId Train ID
	 * @param int $capacity Train capacity (default: 2)
	 * @return void
	 */
	function ensureTestTrain(mysqli $conn, int $trainId, int $capacity = 2): void {
		// TODO: If train table schema differs (different column names), adjust this function
		// Assumes: train table has train_id (PRIMARY KEY) and capacity columns
		
		// Use INSERT ... ON DUPLICATE KEY UPDATE for idempotency
		// This will insert if train doesn't exist, or update capacity if it does
		$stmt = $conn->prepare("INSERT INTO train (train_id, capacity) VALUES (?, ?) 
			ON DUPLICATE KEY UPDATE capacity = VALUES(capacity)");
		$stmt->bind_param("ii", $trainId, $capacity);
		$stmt->execute();
		$stmt->close();
	}
	
	/**
	 * Cleanup test tickets for a specific train and passenger(s)
	 * Also cleans up any orphaned tickets with ticket_id=0 that might cause conflicts
	 * @param mysqli $conn Database connection
	 * @param int $trainId Train ID
	 * @param int|array $passengerIds Single passenger ID or array of passenger IDs
	 * @return void
	 */
	function cleanupTestTickets(mysqli $conn, int $trainId, $passengerIds): void {
		// CRITICAL: First, clean up ANY tickets with ticket_id=0 or NULL that might cause conflicts
		// This is the root cause of "Duplicate entry '0'" errors
		$pkColumn = getTicketPkColumn($conn);
		if ($pkColumn) {
			// Delete any tickets with PK=0 (orphaned/invalid entries)
			// Use direct query to avoid prepared statement issues with column names
			$sql = "DELETE FROM ticket WHERE `$pkColumn` = 0 OR `$pkColumn` IS NULL";
			$conn->query($sql);
			
			// Also check if auto_increment needs to be reset
			// If there are no tickets, we might need to reset auto_increment
			$checkStmt = $conn->prepare("SELECT COUNT(*) as cnt FROM ticket");
			$checkStmt->execute();
			$result = $checkStmt->get_result();
			$row = $result->fetch_assoc();
			$checkStmt->close();
			
			// If table is empty or only has invalid entries, reset auto_increment
			if ($row['cnt'] == 0) {
				$conn->query("ALTER TABLE ticket AUTO_INCREMENT = 1");
			}
		}
		
		// Then clean up tickets for the specific train and passengers
		if (is_array($passengerIds)) {
			// Delete tickets for multiple passengers
			$placeholders = str_repeat('?,', count($passengerIds) - 1) . '?';
			$stmt = $conn->prepare("DELETE FROM ticket WHERE train_id = ? AND passenger_id IN ($placeholders)");
			$types = 'i' . str_repeat('i', count($passengerIds));
			$params = array_merge([$trainId], $passengerIds);
			$stmt->bind_param($types, ...$params);
		} else {
			// Single passenger
			$stmt = $conn->prepare("DELETE FROM ticket WHERE train_id = ? AND passenger_id = ?");
			$stmt->bind_param("ii", $trainId, $passengerIds);
		}
		$stmt->execute();
		$stmt->close();
	}
	
	/**
	 * Check if a trigger exists in the database
	 * @param mysqli $conn Database connection
	 * @param string $triggerName Trigger name to check
	 * @return bool True if trigger exists, false otherwise
	 */
	function checkTriggerExists(mysqli $conn, string $triggerName): bool {
		$stmt = $conn->prepare("
			SELECT COUNT(*) as cnt 
			FROM INFORMATION_SCHEMA.TRIGGERS 
			WHERE TRIGGER_SCHEMA = DATABASE() 
			AND TRIGGER_NAME = ?
		");
		$stmt->bind_param("s", $triggerName);
		$stmt->execute();
		$result = $stmt->get_result();
		$row = $result->fetch_assoc();
		$stmt->close();
		return ($row['cnt'] > 0);
	}
	
	/**
	 * Get all triggers on the ticket table
	 * @param mysqli $conn Database connection
	 * @return array Array of trigger information
	 */
	function getAllTicketTriggers(mysqli $conn): array {
		$stmt = $conn->prepare("
			SELECT TRIGGER_NAME, EVENT_MANIPULATION, EVENT_OBJECT_TABLE, ACTION_TIMING, ACTION_STATEMENT
			FROM INFORMATION_SCHEMA.TRIGGERS 
			WHERE TRIGGER_SCHEMA = DATABASE() 
			AND EVENT_OBJECT_TABLE = 'ticket'
			ORDER BY ACTION_TIMING, EVENT_MANIPULATION
		");
		$stmt->execute();
		$result = $stmt->get_result();
		$triggers = [];
		while ($row = $result->fetch_assoc()) {
			$triggers[] = $row;
		}
		$stmt->close();
		return $triggers;
	}
	
	/**
	 * Get CREATE TABLE statement for ticket table
	 * @param mysqli $conn Database connection
	 * @return string CREATE TABLE statement
	 */
	function getTicketTableSchema(mysqli $conn): string {
		$result = $conn->query("SHOW CREATE TABLE ticket");
		$row = $result->fetch_assoc();
		return $row['Create Table'] ?? 'N/A';
	}
	
	/**
	 * Get all indexes and constraints on ticket table
	 * @param mysqli $conn Database connection
	 * @return array Array of index information
	 */
	function getTicketTableIndexes(mysqli $conn): array {
		$result = $conn->query("SHOW INDEX FROM ticket");
		$indexes = [];
		while ($row = $result->fetch_assoc()) {
			$indexes[] = $row;
		}
		return $indexes;
	}
	
	/**
	 * Get all unique constraints on ticket table
	 * @param mysqli $conn Database connection
	 * @return array Array of unique constraint information
	 */
	function getTicketUniqueConstraints(mysqli $conn): array {
		$stmt = $conn->prepare("
			SELECT 
				t.CONSTRAINT_NAME,
				t.CONSTRAINT_TYPE,
				k.COLUMN_NAME,
				k.ORDINAL_POSITION
			FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS t
			JOIN INFORMATION_SCHEMA.KEY_COLUMN_USAGE k
				ON t.CONSTRAINT_NAME = k.CONSTRAINT_NAME
				AND t.TABLE_SCHEMA = k.TABLE_SCHEMA
				AND t.TABLE_NAME = k.TABLE_NAME
			WHERE t.TABLE_SCHEMA = DATABASE()
				AND t.TABLE_NAME = 'ticket'
				AND t.CONSTRAINT_TYPE IN ('UNIQUE', 'PRIMARY KEY')
			ORDER BY t.CONSTRAINT_NAME, k.ORDINAL_POSITION
		");
		$stmt->execute();
		$result = $stmt->get_result();
		$constraints = [];
		while ($row = $result->fetch_assoc()) {
			$constraints[] = $row;
		}
		$stmt->close();
		return $constraints;
	}
	
	/**
	 * Get count of ACTIVE tickets for a specific train
	 * @param mysqli $conn Database connection
	 * @param int $trainId Train ID
	 * @return int Count of ACTIVE tickets
	 */
	function getActiveTicketCount(mysqli $conn, int $trainId): int {
		$stmt = $conn->prepare("SELECT COUNT(*) as cnt FROM ticket WHERE train_id = ? AND status = 'ACTIVE'");
		$stmt->bind_param("i", $trainId);
		$stmt->execute();
		$result = $stmt->get_result();
		$row = $result->fetch_assoc();
		$stmt->close();
		return (int)$row['cnt'];
	}
	
	/**
	 * Get train capacity
	 * @param mysqli $conn Database connection
	 * @param int $trainId Train ID
	 * @return int|null Train capacity or null if train doesn't exist
	 */
	function getTrainCapacity(mysqli $conn, int $trainId): ?int {
		$stmt = $conn->prepare("SELECT capacity FROM train WHERE train_id = ?");
		$stmt->bind_param("i", $trainId);
		$stmt->execute();
		$result = $stmt->get_result();
		$stmt->close();
		
		if ($result->num_rows == 0) {
			return null;
		}
		
		$row = $result->fetch_assoc();
		return (int)$row['capacity'];
	}
	
	/**
	 * Get all tickets for a train with details (for debugging)
	 * @param mysqli $conn Database connection
	 * @param int $trainId Train ID
	 * @return array Array of ticket details
	 */
	function getTicketDetails(mysqli $conn, int $trainId): array {
		$stmt = $conn->prepare("SELECT * FROM ticket WHERE train_id = ? ORDER BY passenger_id");
		$stmt->bind_param("i", $trainId);
		$stmt->execute();
		$result = $stmt->get_result();
		$tickets = [];
		while ($row = $result->fetch_assoc()) {
			$tickets[] = $row;
		}
		$stmt->close();
		return $tickets;
	}
	
	/**
	 * Get next available ticket_id (if ticket_id is not AUTO_INCREMENT)
	 * @param mysqli $conn Database connection
	 * @return int Next available ticket_id
	 */
	function getNextTicketId(mysqli $conn): int {
		$result = $conn->query("SELECT COALESCE(MAX(ticket_id), 0) + 1 AS next_id FROM ticket");
		$row = $result->fetch_assoc();
		return (int)$row['next_id'];
	}
	
	/**
	 * Check if ticket_id column is AUTO_INCREMENT
	 * @param mysqli $conn Database connection
	 * @return bool True if AUTO_INCREMENT, false otherwise
	 */
	function isTicketIdAutoIncrement(mysqli $conn): bool {
		$stmt = $conn->prepare("
			SELECT EXTRA
			FROM INFORMATION_SCHEMA.COLUMNS
			WHERE TABLE_SCHEMA = DATABASE()
				AND TABLE_NAME = 'ticket'
				AND COLUMN_NAME = 'ticket_id'
		");
		$stmt->execute();
		$result = $stmt->get_result();
		$row = $result->fetch_assoc();
		$stmt->close();
		
		if ($row && isset($row['EXTRA'])) {
			return strpos(strtolower($row['EXTRA']), 'auto_increment') !== false;
		}
		return false;
	}
	
	/**
	 * Insert a ticket using the helper function
	 * If ticket_id is not AUTO_INCREMENT, manually assigns ticket_id
	 * @param mysqli $conn Database connection
	 * @param int $trainId Train ID
	 * @param int $passengerId Passenger ID
	 * @param string $status Ticket status (e.g., 'ACTIVE', 'CANCELLED')
	 * @return array Debug array with 'sql', 'columns', 'values', 'pkColumn' keys
	 * @throws Exception if PK column is detected in SQL or values contain 0 for PK
	 */
	function insertTicket(mysqli $conn, int $trainId, int $passengerId, string $status): array {
		$colInfo = getTicketInsertableColumns($conn);
		$columns = $colInfo['columns'];
		$placeholders = $colInfo['placeholders'];
		$bindTypes = $colInfo['bindtypes'];
		$values = $colInfo['values'];
		$pkColumn = $colInfo['pkColumn'];
		
		// CRITICAL: If ticket_id is NOT AUTO_INCREMENT, we must manually assign it
		$isAutoIncrement = isTicketIdAutoIncrement($conn);
		$manualTicketId = null;
		
		if (!$isAutoIncrement && $pkColumn === 'ticket_id') {
			// Get next available ticket_id
			$manualTicketId = getNextTicketId($conn);
			
			// Add ticket_id to columns and values
			array_unshift($columns, $pkColumn);
			array_unshift($values, $manualTicketId);
			$placeholders = '?' . (strlen($placeholders) > 0 ? ', ' . $placeholders : '');
			$bindTypes = 'i' . $bindTypes;
		}
		
		// EXPLICIT CHECK: Verify PK column handling
		// If AUTO_INCREMENT, PK should NOT be in columns
		// If NOT AUTO_INCREMENT, PK MUST be in columns (we just added it)
		if ($isAutoIncrement && $pkColumn && in_array($pkColumn, $columns)) {
			throw new Exception("PK column '$pkColumn' found in columns but it's AUTO_INCREMENT: " . implode(', ', $columns));
		}
		if (!$isAutoIncrement && $pkColumn && !in_array($pkColumn, $columns)) {
			throw new Exception("PK column '$pkColumn' NOT found in columns but it's NOT AUTO_INCREMENT: " . implode(', ', $columns));
		}
		
		// Ensure values array matches columns array BEFORE overriding
		if (count($columns) !== count($values)) {
			throw new Exception("Column count mismatch BEFORE override: " . count($columns) . " columns but " . count($values) . " values. Columns: " . implode(', ', $columns));
		}
		
		// Override train_id, passenger_id, status with provided values
		// Build a map to ensure we update the correct indices
		$columnIndexMap = [];
		foreach ($columns as $idx => $colName) {
			$columnIndexMap[$colName] = $idx;
		}
		
		// Update values using the map
		if (isset($columnIndexMap['train_id'])) {
			$values[$columnIndexMap['train_id']] = $trainId;
		}
		if (isset($columnIndexMap['passenger_id'])) {
			$values[$columnIndexMap['passenger_id']] = $passengerId;
		}
		if (isset($columnIndexMap['status'])) {
			$values[$columnIndexMap['status']] = $status;
		}
		
		// Validate no 0 values in critical columns
		foreach ($columns as $idx => $colName) {
			if (in_array($colName, ['train_id', 'passenger_id']) && isset($values[$idx]) && $values[$idx] === 0) {
				throw new Exception("CRITICAL: Value 0 detected for column '$colName' at index $idx. This should not happen!");
			}
		}
		
		// Ensure values array still matches columns array AFTER overriding
		if (count($columns) !== count($values)) {
			throw new Exception("Column count mismatch AFTER override: " . count($columns) . " columns but " . count($values) . " values. Columns: " . implode(', ', $columns));
		}
		
		// Build SQL - store for debugging
		$columnsStr = '(' . implode(', ', $columns) . ')';
		$placeholdersStr = '(' . $placeholders . ')';
		$sql = "INSERT INTO ticket $columnsStr VALUES $placeholdersStr";
		
		// DEBUG: Log the exact SQL query string and values
		error_log("insertTicket() DEBUG: SQL = $sql");
		error_log("insertTicket() DEBUG: Values = " . json_encode($values));
		error_log("insertTicket() DEBUG: train_id=$trainId, passenger_id=$passengerId, status=$status");
		
		// Debug: Log the actual values being bound (for troubleshooting)
		$debugValues = $values;
		
		// PRE-EXECUTION VALIDATION: Check PK column handling based on AUTO_INCREMENT
		if ($isAutoIncrement) {
			// If AUTO_INCREMENT, PK should NOT be in columns
			if ($pkColumn && in_array($pkColumn, $columns)) {
				throw new Exception("PK column '$pkColumn' FOUND in columns array but it's AUTO_INCREMENT: " . implode(', ', $columns) . " | SQL: " . $sql);
			}
			if ($pkColumn && preg_match('/\b' . preg_quote($pkColumn, '/') . '\b/i', $sql)) {
				throw new Exception("PK column '$pkColumn' FOUND in SQL but it's AUTO_INCREMENT: $sql");
			}
		} else {
			// If NOT AUTO_INCREMENT, PK MUST be in columns (first column)
			if ($pkColumn && !in_array($pkColumn, $columns)) {
				throw new Exception("PK column '$pkColumn' NOT found in columns but it's NOT AUTO_INCREMENT: " . implode(', ', $columns) . " | SQL: " . $sql);
			}
			if ($pkColumn && $columns[0] !== $pkColumn) {
				throw new Exception("PK column '$pkColumn' should be first column but found: " . $columns[0] . " | SQL: " . $sql);
			}
		}
		
		// SAFETY CHECK: Ensure no "VALUES (0" pattern for AUTO_INCREMENT PK
		// (If NOT AUTO_INCREMENT, ticket_id will be > 0, so this check is only for AUTO_INCREMENT)
		if ($isAutoIncrement && preg_match('/VALUES\s*\(\s*0\s*,/i', $sql)) {
			throw new Exception("Refusing to insert explicit PK=0. Detected 'VALUES (0' pattern in SQL: " . $sql);
		}
		
		// SAFETY CHECK: Verify ticket_id value (if manually set)
		if (!$isAutoIncrement && $pkColumn && $manualTicketId !== null) {
			// Verify ticket_id is in first position and has valid value
			if ($columns[0] !== $pkColumn) {
				throw new Exception("CRITICAL: PK column '$pkColumn' should be first but found: " . $columns[0]);
			}
			if ($values[0] !== $manualTicketId || $values[0] <= 0) {
				throw new Exception("CRITICAL: Invalid ticket_id value. Expected: $manualTicketId, Found: " . $values[0]);
			}
		}
		
		// Final validation: Ensure no 0 values that could be mistaken for PK
		foreach ($values as $idx => $val) {
			if ($val === 0 && in_array($columns[$idx], ['train_id', 'passenger_id'])) {
				throw new Exception("CRITICAL: Attempting to bind 0 for column '{$columns[$idx]}' at index $idx. Values: " . json_encode($values));
			}
		}
		
		// CRITICAL: Clean up any tickets with PK=0 RIGHT BEFORE inserting
		// This prevents "Duplicate entry '0'" errors
		if ($pkColumn) {
			$cleanupSql = "DELETE FROM ticket WHERE `$pkColumn` = 0";
			$conn->query($cleanupSql);
		}
		
		$stmt = $conn->prepare($sql);
		if (!$stmt) {
			throw new Exception("Failed to prepare statement. SQL: $sql | Error: " . $conn->error);
		}
		
		// Bind parameters - use references to ensure correct binding
		$bound = $stmt->bind_param($bindTypes, ...$values);
		if (!$bound) {
			throw new Exception("Failed to bind parameters. BindTypes: $bindTypes | Values: " . json_encode($values) . " | Error: " . $stmt->error);
		}
		
		try {
			$executed = $stmt->execute();
			if (!$executed) {
				$error = $stmt->error;
				$stmt->close();
				
				// If it's a duplicate entry '0' error, provide more context and cleanup
				if (strpos($error, "Duplicate entry '0'") !== false) {
					// Try to clean up the problematic entry aggressively
					if ($pkColumn) {
						$conn->query("DELETE FROM ticket WHERE `$pkColumn` = 0");
						// Also try to reset auto_increment if table is empty
						$checkStmt = $conn->query("SELECT COUNT(*) as cnt FROM ticket");
						$checkRow = $checkStmt->fetch_assoc();
						if ($checkRow['cnt'] == 0) {
							$conn->query("ALTER TABLE ticket AUTO_INCREMENT = 1");
						}
					}
					throw new Exception("Duplicate entry '0' error detected. Cleaned up ticket_id=0 entries.\n\n" .
						"This usually means there was an existing ticket with ticket_id=0.\n" .
						"SQL: $sql\n" .
						"Columns: " . implode(', ', $columns) . "\n" .
						"Values: " . json_encode($values) . "\n" .
						"PK Column: " . ($pkColumn ?: 'NULL') . "\n" .
						"Original error: $error\n\n" .
						"Please try again - the cleanup should have removed the problematic entry.");
				}
				
				throw new Exception("Failed to execute INSERT. SQL: $sql | BindTypes: $bindTypes | Values: " . json_encode($values) . " | Error: $error");
			}
			
			// Get affected rows to verify insert succeeded
			$affectedRows = $stmt->affected_rows;
		} catch (mysqli_sql_exception $e) {
			$stmt->close();
			$error = $e->getMessage();
			$errorCode = $e->getCode();
			
			// Check for unique constraint violation (error code 1062)
			if ($errorCode == 1062 || strpos($error, "Duplicate entry") !== false) {
				// Check if it's a unique constraint on (train_id, passenger_id)
				if (strpos($error, "passenger_id") !== false || strpos($error, "train_id") !== false || 
				    strpos($error, "Duplicate entry") !== false) {
					throw new Exception("Unique constraint violation: A ticket already exists for train_id=$trainId and passenger_id=$passengerId.\n\n" .
						"This means the cleanup did not remove the existing ticket, or the ticket was inserted between cleanup and insert.\n" .
						"SQL: $sql\n" .
						"Values: " . json_encode($values) . "\n" .
						"Error code: $errorCode\n" .
						"Original error: $error\n\n" .
						"Please ensure cleanup removes all existing tickets before inserting.");
				}
			}
			
			// If it's a duplicate entry '0' error, provide more context and cleanup
			if (strpos($error, "Duplicate entry '0'") !== false) {
				// Try to clean up the problematic entry aggressively
				if ($pkColumn) {
					$conn->query("DELETE FROM ticket WHERE `$pkColumn` = 0");
					// Also try to reset auto_increment if table is empty
					$checkStmt = $conn->query("SELECT COUNT(*) as cnt FROM ticket");
					$checkRow = $checkStmt->fetch_assoc();
					if ($checkRow['cnt'] == 0) {
						$conn->query("ALTER TABLE ticket AUTO_INCREMENT = 1");
					}
				}
				throw new Exception("Duplicate entry '0' error detected. Cleaned up ticket_id=0 entries.\n\n" .
					"This usually means there was an existing ticket with ticket_id=0.\n" .
					"SQL: $sql\n" .
					"Columns: " . implode(', ', $columns) . "\n" .
					"Values: " . json_encode($values) . "\n" .
					"PK Column: " . ($pkColumn ?: 'NULL') . "\n" .
					"Original error: $error\n\n" .
					"Please try again - the cleanup should have removed the problematic entry.");
			}
			
			throw $e;
		}
		
		$affectedRows = $stmt->affected_rows;
		$stmt->close();
		
		// Verify that a row was actually inserted
		if ($affectedRows === 0) {
			throw new Exception("INSERT affected 0 rows. This might indicate a unique constraint violation that was silently ignored.\n\n" .
				"SQL: $sql\n" .
				"Values: " . json_encode($values) . "\n" .
				"Train ID: $trainId, Passenger ID: $passengerId, Status: $status");
		}
		
		// CRITICAL: Verify the ticket actually exists in the database after insert
		// This catches cases where affected_rows > 0 but ticket doesn't exist (rollback, trigger, etc.)
		$verifyStmt = $conn->prepare("SELECT COUNT(*) as cnt FROM ticket WHERE train_id = ? AND passenger_id = ? AND status = ?");
		$verifyStmt->bind_param("iis", $trainId, $passengerId, $status);
		$verifyStmt->execute();
		$verifyResult = $verifyStmt->get_result();
		$verifyRow = $verifyResult->fetch_assoc();
		$verifyCount = (int)$verifyRow['cnt'];
		$verifyStmt->close();
		
		if ($verifyCount === 0) {
			throw new Exception("INSERT reported affected_rows=$affectedRows but ticket was not found in database. " .
				"This suggests the insert was rolled back or failed silently.\n\n" .
				"SQL: $sql\n" .
				"Values: " . json_encode($values) . "\n" .
				"Train ID: $trainId, Passenger ID: $passengerId, Status: $status\n" .
				"Verification query found $verifyCount tickets matching these criteria.");
		}
		
		if ($verifyCount > 1) {
			throw new Exception("INSERT created $verifyCount tickets (expected 1). This suggests a duplicate insert or trigger issue.\n\n" .
				"SQL: $sql\n" .
				"Values: " . json_encode($values) . "\n" .
				"Train ID: $trainId, Passenger ID: $passengerId, Status: $status");
		}
		
		// Return debug array
		return [
			'sql' => $sql,
			'columns' => $columns,
			'values' => $debugValues,
			'pkColumn' => $pkColumn,
			'bindTypes' => $bindTypes,
			'affectedRows' => $affectedRows,
			'verifiedCount' => $verifyCount,
			'isAutoIncrement' => $isAutoIncrement,
			'manualTicketId' => $manualTicketId
		];
	}
?>

