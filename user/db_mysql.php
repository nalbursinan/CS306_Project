<?php
	// MySQL database connection using mysqli
	$host = 'localhost';
	$user = 'root';
	$password = '';
	$database = 'cs306';
	
	// Attempt to connect to MySQL server
	$conn = new mysqli($host, $user, $password);
	
	// Check connection to server
	if ($conn->connect_error) {
		die("Connection failed: " . $conn->connect_error);
	}
	
	// Check if database exists
	$db_check = $conn->query("SHOW DATABASES LIKE '$database'");
	
	if ($db_check->num_rows == 0) {
		// TODO: Database 'cs306' does not exist. Create it or update connection settings.
		// Connection established to MySQL server, but database not selected.
	} else {
		// Database exists, select it
		if (!$conn->select_db($database)) {
			die("Error selecting database: " . $conn->error);
		}
	}
	
	// Return connection object
	return $conn;
?>

