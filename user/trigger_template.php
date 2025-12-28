<?php
	/**
	 * Shared template functions for trigger pages
	 * All trigger pages should use these functions for consistent UI
	 */
	
	/**
	 * Render the trigger page header
	 * @param string $triggerNumber Trigger number (e.g., "1", "2")
	 * @param string $triggerName Trigger name (e.g., "trg_ticket_check_capacity")
	 * @param string $triggerEvent Trigger event (e.g., "BEFORE INSERT ON ticket")
	 * @param string $triggerLogic Description of trigger logic
	 */
	function renderTriggerHeader($triggerNumber, $triggerName, $triggerEvent, $triggerLogic) {
		echo "<h1>Trigger $triggerNumber: $triggerName</h1>\n";
		echo "<p><strong>Trigger:</strong> $triggerEvent</p>\n";
		echo "<p><strong>Logic:</strong> $triggerLogic</p>\n";
	}
	
	/**
	 * Render the output message box
	 * @param string $message Message to display
	 * @param string $messageType Type: "success", "error", or "info"
	 */
	function renderMessage($message, $messageType) {
		if ($message) {
			echo "<div class=\"message $messageType\">\n";
			echo htmlspecialchars($message);
			echo "</div>\n";
		}
	}
	
	/**
	 * Render case section with button
	 * @param int $caseNumber Case number (1, 2, or 3)
	 * @param string $title Case title
	 * @param string $description Case description
	 */
	function renderCaseSection($caseNumber, $title, $description) {
		$buttonClass = "btn-case$caseNumber";
		$colors = [
			1 => ["bg" => "#28a745", "hover" => "#218838", "text" => "white"],
			2 => ["bg" => "#dc3545", "hover" => "#c82333", "text" => "white"],
			3 => ["bg" => "#17a2b8", "hover" => "#138496", "text" => "white"]
		];
		$color = $colors[$caseNumber];
		
		echo "<div class=\"case-section\">\n";
		echo "<h3>CASE $caseNumber: $title</h3>\n";
		echo "<p>$description</p>\n";
		echo "<form method=\"POST\" action=\"\">\n";
		echo "<input type=\"hidden\" name=\"case\" value=\"$caseNumber\">\n";
		echo "<button type=\"submit\" class=\"btn-case$caseNumber\">Run CASE $caseNumber</button>\n";
		echo "</form>\n";
		echo "</div>\n";
	}
	
	/**
	 * Render the complete trigger page HTML structure
	 * @param string $triggerNumber Trigger number
	 * @param string $triggerName Trigger name
	 * @param string $triggerEvent Trigger event
	 * @param string $triggerLogic Trigger logic description
	 * @param array $cases Array of case definitions: [["title" => "...", "desc" => "..."], ...]
	 * @param string $message Output message
	 * @param string $messageType Message type
	 */
	function renderTriggerPage($triggerNumber, $triggerName, $triggerEvent, $triggerLogic, $cases, $message = "", $messageType = "") {
		?>
<!DOCTYPE html>
<html>
<head>
	<title>Trigger <?php echo htmlspecialchars($triggerNumber); ?> - <?php echo htmlspecialchars($triggerName); ?></title>
	<style>
		body {
			font-family: Arial, sans-serif;
			max-width: 900px;
			margin: 50px auto;
			padding: 20px;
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
		.info {
			background-color: #d1ecf1;
			color: #0c5460;
			border: 1px solid #bee5eb;
		}
		.case-section {
			margin: 25px 0;
			padding: 15px;
			background-color: #f8f9fa;
			border: 1px solid #dee2e6;
			border-radius: 5px;
		}
		.case-section h3 {
			margin-top: 0;
			color: #007bff;
		}
		.case-section p {
			margin: 10px 0;
			color: #666;
		}
		button {
			padding: 10px 20px;
			margin: 10px 10px 10px 0;
			font-size: 16px;
			cursor: pointer;
			border: none;
			border-radius: 5px;
		}
		.btn-case1 {
			background-color: #28a745;
			color: white;
		}
		.btn-case2 {
			background-color: #dc3545;
			color: white;
		}
		.btn-case3 {
			background-color: #17a2b8;
			color: white;
		}
		.btn-case1:hover {
			background-color: #218838;
		}
		.btn-case2:hover {
			background-color: #c82333;
		}
		.btn-case3:hover {
			background-color: #138496;
		}
		.back-link {
			display: inline-block;
			margin-top: 20px;
			padding: 10px 20px;
			background-color: #6c757d;
			color: white;
			text-decoration: none;
			border-radius: 5px;
		}
		.back-link:hover {
			background-color: #5a6268;
		}
	</style>
</head>
<body>
<?php
		renderTriggerHeader($triggerNumber, $triggerName, $triggerEvent, $triggerLogic);
		renderMessage($message, $messageType);
		
		// Render case sections
		foreach ($cases as $index => $case) {
			renderCaseSection($index + 1, $case['title'], $case['description']);
		}
		
		echo "<a href=\"index.php\" class=\"back-link\">← Go to Homepage</a>\n";
		?>
</body>
</html>
<?php
	}
?>

