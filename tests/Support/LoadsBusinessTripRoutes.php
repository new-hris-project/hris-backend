<?php

namespace Tests\Support;

/** Loads the routes of the old API (routes/api.php), which HRIS only has with HRIS_BUSINESS_TRIP=on. */
trait LoadsBusinessTripRoutes
{
    public function createApplication()
    {
        $_ENV['HRIS_BUSINESS_TRIP'] = $_SERVER['HRIS_BUSINESS_TRIP'] = 'on';
        putenv('HRIS_BUSINESS_TRIP=on');
        try {
            return parent::createApplication();
        } finally {
            unset($_ENV['HRIS_BUSINESS_TRIP'], $_SERVER['HRIS_BUSINESS_TRIP']);
            putenv('HRIS_BUSINESS_TRIP');
        }
    }
}
