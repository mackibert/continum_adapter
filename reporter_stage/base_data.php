<?php
require_once __DIR__.'/config.php';
requireModule('bestellungen');
require_once __DIR__.'/lib/orders_legacy.php';
ordersLegacyRedirect('base_data');
