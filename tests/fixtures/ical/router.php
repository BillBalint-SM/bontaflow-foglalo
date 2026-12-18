<?php
// Router for the test calendar server: /moved.ics answers 302 to the weekdays fixture, anything else is served as a file.
if (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) === '/moved.ics') { header('Location: /weekdays.ics', true, 302); return true; }
return false;
