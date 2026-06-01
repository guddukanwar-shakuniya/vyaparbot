<?php
// Simple script to check the server's outbound IP address
// This is useful for verifying which IP needs to be whitelisted by BillDesk

try {
    $ip = file_get_contents('https://api.ipify.org');
    echo "<h1>Server Outbound IP: " . htmlspecialchars($ip) . "</h1>";
    echo "<p>Please ensure this IP is whitelisted in the BillDesk Production Dashboard.</p>";
} catch (Exception $e) {
    echo "Error fetching IP: " . $e->getMessage();
}
