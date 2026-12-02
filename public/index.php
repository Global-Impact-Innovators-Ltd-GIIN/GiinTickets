<?php
// GIIN Ticketing System - buyer hub entry point. Buyer only.
// No staff or platform links in the buyer hub.
// No em dashes or en dashes in this file.

require __DIR__ . '/../src/bootstrap.php';

use GTS\Pages\Buyer;

echo Buyer::handle();
