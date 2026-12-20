<?php
// Stands in for a running cloudflared in priest_assignment_test.php: answers /quicktunnel the way it does.
if (PHP_SAPI !== 'cli-server') { http_response_code(404); exit; }
header('Content-Type: application/json');
echo json_encode(['hostname' => 'zztest-phone-link.trycloudflare.com']);
