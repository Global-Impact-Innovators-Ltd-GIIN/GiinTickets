<?php
// GIIN Ticketing System - staff portal entry point.
// Separate from the buyer hub (public/index.php) and from the platform
// portal (public/platform.php). All logic lives in GTS\Pages\Staff and
// GTS\Pages\Organizer. No em dashes or en dashes in this file.

require __DIR__ . '/../src/bootstrap.php';

use GTS\Pages\Staff;

Staff::handle();
