<?php
	// CS306 Phase 3 - Homepage
?>
<!DOCTYPE html>
<html>
<head>
	<title>CS306 Phase 3</title>
	<style>
		body {
			font-family: Arial, sans-serif;
			max-width: 1000px;
			margin: 50px auto;
			padding: 20px;
		}
		h1 {
			color: #333;
		}
		h2 {
			color: #555;
			margin-top: 40px;
			border-bottom: 2px solid #007bff;
			padding-bottom: 10px;
		}
		section {
			margin: 30px 0;
		}
		.item {
			background-color: #f8f9fa;
			border: 1px solid #dee2e6;
			border-radius: 5px;
			padding: 15px;
			margin: 15px 0;
		}
		.item h3 {
			margin: 0 0 10px 0;
			color: #007bff;
		}
		.item p {
			margin: 5px 0;
			color: #666;
		}
		.item a {
			display: inline-block;
			margin-top: 10px;
			padding: 8px 16px;
			background-color: #007bff;
			color: white;
			text-decoration: none;
			border-radius: 4px;
			font-size: 14px;
		}
		.item a:hover {
			background-color: #0056b3;
		}
		.responsible {
			font-style: italic;
			color: #888;
			font-size: 13px;
		}
		.support-section {
			margin-top: 40px;
			padding-top: 20px;
			border-top: 2px solid #dee2e6;
		}
		.support-section a {
			display: inline-block;
			padding: 10px 20px;
			background-color: #6c757d;
			color: white;
			text-decoration: none;
			border-radius: 5px;
		}
		.support-section a:hover {
			background-color: #5a6268;
		}
	</style>
</head>
<body>
	<h1>CS306 Phase 3</h1>
	
	<section>
		<h2>Triggers</h2>
		
		<div class="item">
			<h3>Trigger 1: trg_ticket_check_capacity</h3>
			<p>Description: Checks if train capacity is full (count of ACTIVE tickets >= capacity). If full, raises SQLSTATE '45000' with message 'This train is already fully booked.'</p>
			<p class="responsible">Responsible: [Member 1 Name]</p>
			<a href="trigger_1.php">Test Trigger 1</a>
		</div>
		
		<div class="item">
			<h3>Trigger 2: trg_ticket_status_lock</h3>
			<p>Description: If OLD.status IN ('CANCELLED','USED','EXPIRED') AND NEW.status='ACTIVE', then raises SQLSTATE '45000' with message 'Ticket status cannot be changed back to ACTIVE once it is CANCELLED, USED, or EXPIRED.'</p>
			<p class="responsible">Responsible: [Member 2 Name]</p>
			<a href="trigger_2.php">Test Trigger 2</a>
		</div>
		
		<div class="item">
			<h3>Trigger 3: trg_personnel_default_shift</h3>
			<p>Description: Assigns default shift hours when empty; otherwise leaves provided value unchanged</p>
			<p class="responsible">Responsible: [Member 3 Name]</p>
			<a href="trigger_3.php">Test Trigger 3</a>
		</div>
		
		<div class="item">
			<h3>Trigger 4: trg_stop_time_check</h3>
			<p>Description: Prevents insertion if departure_time is earlier than arrival_time when both are provided</p>
			<p class="responsible">Responsible: [Member 4 Name]</p>
			<a href="trigger_4.php">Test Trigger 4</a>
		</div>
	</section>
	
	<section>
		<h2>Stored Procedures</h2>
		
		<div class="item">
			<h3>Stored Procedure 1: sp_get_station_overview</h3>
			<p>Description: Retrieves comprehensive overview of a station including platforms, lounges, and personnel count</p>
			<p class="responsible">Responsible: [Member 1 Name]</p>
			<a href="sp_1.php">Test Stored Procedure 1</a>
		</div>
		
		<div class="item">
			<h3>Stored Procedure 2: sp_get_company_overview</h3>
			<p>Description: Retrieves comprehensive overview of a company including trains and drivers</p>
			<p class="responsible">Responsible: [Member 2 Name]</p>
			<a href="sp_2.php">Test Stored Procedure 2</a>
		</div>
		
		<div class="item">
			<h3>Stored Procedure 3: sp_cancel_ticket</h3>
			<p>Description: Cancels a ticket by updating its status to CANCELLED</p>
			<p class="responsible">Responsible: [Member 3 Name]</p>
			<a href="sp_3.php">Test Stored Procedure 3</a>
		</div>
		
		<div class="item">
			<h3>Stored Procedure 4: sp_sell_ticket</h3>
			<p>Description: Sells a ticket by inserting a new ticket record with passenger, train, seat, class, and price information</p>
			<p class="responsible">Responsible: [Member 4 Name]</p>
			<a href="sp_4.php">Test Stored Procedure 4</a>
		</div>
	</section>
	
	<div class="support-section">
		<a href="tickets.php">Support Tickets</a>
	</div>
</body>
</html>
