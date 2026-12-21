<?php

declare(strict_types=1);

namespace Energetic\M2EnergeticCollector\Api;

interface ConceptProviderInterface
{
    /**
     * @return ConceptDTOInterface
     */
    public function provide();
}
