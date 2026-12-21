<?php

declare(strict_types=1);

namespace Energetic\M2EnergeticCollector\Service;

use Magento\Framework\HTTP\Client\Curl;

class ScheduleGenerationCurlClient extends Curl implements ScheduleGenerationTransportInterface
{
    /**
     * @var bool
     */
    private $ignoreInformationalResponse = false;

    public function put($url, $body)
    {
        $this->ignoreInformationalResponse = false;
        $this->setOption(CURLOPT_CUSTOMREQUEST, 'PUT');
        parent::post($url, $body);
    }

    protected function parseHeaders($ch, $data)
    {
        $line = trim((string) $data);
        if ($this->ignoreInformationalResponse) {
            if ('' === $line) {
                $this->ignoreInformationalResponse = false;
            }

            return strlen((string) $data);
        }

        if (preg_match('/^HTTP\/\S+\s+(1\d\d)(?:\s|$)/i', $line, $matches)
            && 101 !== (int) $matches[1]
        ) {
            $this->ignoreInformationalResponse = true;

            return strlen((string) $data);
        }

        return parent::parseHeaders($ch, $data);
    }
}
