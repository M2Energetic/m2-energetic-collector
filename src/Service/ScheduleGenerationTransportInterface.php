<?php

declare(strict_types=1);

namespace Energetic\M2EnergeticCollector\Service;

interface ScheduleGenerationTransportInterface
{
    public function setTimeout($timeout);

    public function setHeaders($headers);

    public function setOptions($options);

    public function post($url, $body);

    public function get($url);

    public function put($url, $body);

    public function setOption($key, $value);

    public function getStatus();

    public function getBody();
}
