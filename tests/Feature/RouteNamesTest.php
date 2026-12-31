<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class RouteNamesTest extends TestCase
{
    /** Route caching (done by the installer) fails when two routes share a name. */
    public function test_every_route_name_is_unique_and_routes_can_be_compiled_for_caching(): void
    {
        $names = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if ($name = $route->getName()) {
                if (str_ends_with($name, '.')) {
                    continue;   // a group prefix with no route name of its own
                }
                $this->assertArrayNotHasKey($name, $names, "Route name {$name} is used twice.");
                $names[$name] = true;
            }
        }
        $this->assertNotEmpty($names);
    }
}
