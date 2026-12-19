<?php
declare(strict_types=1);

namespace Test\Support\Interfaces;

use Archetype\Mapping\Mapper;
use Archetype\Mapping\Update;
use Test\Support\WeatherStation;

#[Mapper(namespace: 'Test\Generated\HybridWeather', xml: 'weather.xml')]
interface HybridWeatherRepository
{
    public function readStation(int $id): ?WeatherStation;

    #[Update(sql: 'UPDATE stations SET temperature = #{station.temperature} WHERE id = #{station.id}')]
    public function changeTemperature(WeatherStation $station): void;
}
