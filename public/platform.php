<?php
// GIIN Ticketing System - Platform Owner portal entry point.
// Separate from the buyer hub (public/index.php) and from the staff
// portal (public/staff.php). All logic lives in GTS\Pages\Platform.
// No em dashes or en dashes in this file.

require __DIR__ . '/../src/bootstrap.php';

use GTS\Pages\Platform;

Platform::handle();
