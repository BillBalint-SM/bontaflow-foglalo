<?php
// Router for a test web server that answers 200 to every address, like a host whose own error page says 200.
http_response_code(200);
echo '<!DOCTYPE html><title>Page not found</title><p>Sorry, nothing here.</p>';
