<?php
// The only file under the web root; code, config and bookings stay one level up.
ini_set('display_errors', '0'); // errors go to the log, never to the visitor
require __DIR__ . '/../src/App.php';
App::main();
