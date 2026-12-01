<?php

declare(strict_types=1);

namespace PCODE\M2EnergeticCollector\Service;

use Magento\Framework\HTTP\Client\Curl;

class ScheduleGenerationCurlClient extends Curl implements ScheduleGenerationTransportInterface
{
    public function put($url, $body)
    {
        $this->setOption(CURLOPT_CUSTOMREQUEST, 'PUT');
        parent::post($url, $body);
    }
}
