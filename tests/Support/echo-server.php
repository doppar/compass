<?php

http_response_code((int) ($_GET['status'] ?? 200));
header('Content-Type: application/json');

echo json_encode([
    'method' => $_SERVER['REQUEST_METHOD'],
    'key' => $_SERVER['HTTP_X_KEY'] ?? null,
    'body' => file_get_contents('php://input'),
]);
