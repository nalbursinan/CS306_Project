# Bug Fix Summary: First Ticket Disappears in Trigger_1 Case 2

## Problem
After inserting the 2nd ticket (same train_id, different passenger_id), the first ticket disappears. This should NOT happen - we want multiple tickets per train_id until capacity is reached.

## Root Cause
The most likely cause is a **UNIQUE constraint on `train_id`** in the ticket table. When MySQL encounters a UNIQUE constraint violation:
- If using `INSERT`, it fails with error 1062
- If using `REPLACE INTO` or `INSERT ... ON DUPLICATE KEY UPDATE`, it replaces/updates the existing row

## Investigation Steps

### 1. Check Database Schema
Run the diagnostic code in `run_case_2()` which now includes:
- `SHOW CREATE TABLE ticket;`
- `SHOW INDEX FROM ticket;`
- List of all UNIQUE constraints
- List of all triggers

### 2. Check PHP Code
The `insertTicket()` function uses plain `INSERT INTO` (not REPLACE or ON DUPLICATE KEY UPDATE), so the issue is likely in the database schema.

### 3. Check for DELETE Statements
The cleanup code only deletes tickets:
- Before inserts (cleanup phase)
- For specific train_id + passenger_id combinations
- For PK=0 entries (orphaned tickets)

No DELETE statements run between the first and second insert.

## Fix

### SQL Fix
```sql
-- 1. Check for UNIQUE constraint on train_id
SELECT 
    t.CONSTRAINT_NAME,
    t.CONSTRAINT_TYPE,
    k.COLUMN_NAME
FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS t
JOIN INFORMATION_SCHEMA.KEY_COLUMN_USAGE k
    ON t.CONSTRAINT_NAME = k.CONSTRAINT_NAME
    AND t.TABLE_SCHEMA = k.TABLE_SCHEMA
    AND t.TABLE_NAME = k.TABLE_NAME
WHERE t.TABLE_SCHEMA = DATABASE()
    AND t.TABLE_NAME = 'ticket'
    AND t.CONSTRAINT_TYPE = 'UNIQUE'
    AND k.COLUMN_NAME = 'train_id';

-- 2. Remove UNIQUE constraint (replace 'constraint_name' with actual name)
ALTER TABLE ticket DROP INDEX `constraint_name`;

-- 3. Verify fix
SHOW INDEX FROM ticket;
-- Should NOT show UNIQUE on train_id alone
```

### Correct Schema
The ticket table should have:
- **PRIMARY KEY** on `ticket_id` (AUTO_INCREMENT), OR
- **PRIMARY KEY** on `(train_id, passenger_id)` if one passenger can have multiple tickets
- **NO UNIQUE constraint** on `train_id` alone
- Foreign keys to `train` and `passenger` tables

### Example Correct Schema
```sql
CREATE TABLE ticket (
    ticket_id INT AUTO_INCREMENT PRIMARY KEY,
    train_id INT NOT NULL,
    passenger_id INT NOT NULL,
    status VARCHAR(20) NOT NULL,
    -- other columns...
    FOREIGN KEY (train_id) REFERENCES train(train_id),
    FOREIGN KEY (passenger_id) REFERENCES passenger(passenger_id),
    INDEX idx_train_status (train_id, status)  -- for trigger performance
);
```

## Code Changes Made

### 1. Added Diagnostic Functions (`test_helpers.php`)
- `getTicketTableSchema()` - Returns CREATE TABLE statement
- `getTicketTableIndexes()` - Returns all indexes
- `getTicketUniqueConstraints()` - Returns all UNIQUE constraints

### 2. Enhanced `run_case_2()` (`trigger_1.php`)
- Checks for UNIQUE constraint on `train_id` at the start
- Shows full schema debug information
- Shows exact SQL queries executed
- Better error messages with schema information

### 3. Enhanced `insertTicket()` (`test_helpers.php`)
- Added debug logging for SQL queries
- Shows exact values being bound

## Testing
After applying the fix:
1. Run Trigger_1 Case 2
2. Verify both tickets exist after second insert
3. Verify third insert is blocked by trigger
4. Check debug output shows no UNIQUE constraint on train_id

## Expected Behavior
- Insert 1: passenger_id=1, train_id=9001 → SUCCESS (1 ACTIVE ticket)
- Insert 2: passenger_id=2, train_id=9001 → SUCCESS (2 ACTIVE tickets)
- Insert 3: passenger_id=3, train_id=9001 → FAIL (trigger blocks, capacity full)

