<?php
declare(strict_types=1);

namespace Test\Support\Interfaces;

use Test\Support\WeatherStation;

interface StationReadings
{
    /** @return list<WeatherStation> */
    public function stations(): array;

    public function readStation(int $id): WeatherStation;

    public function changeTemperature(WeatherStation $station): void;
}
