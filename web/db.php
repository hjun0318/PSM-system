<?php 
$host = "db"; 
$user = "root"; 
$password = "psm"; 
$database = "psm_db"; 
  
$conn = mysqli_connect($host, $user, $password, $database); 
  
if (!$conn) { 
    die("Database connection failed: " . mysqli_connect_error()); 
} 
?>