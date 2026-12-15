<?php

declare(strict_types=1);

namespace Test\MultiFlexi\Flow;

use MultiFlexi\Flow\FlowRepository;
use PHPUnit\Framework\TestCase;

/**
 * @covers \MultiFlexi\Flow\FlowRepository::isJobTrigger
 */
final class FlowJobTriggerTest extends TestCase
{
    public function testTriggerFlagAcceptsBoolAndString(): void
    {
        $this->assertTrue(FlowRepository::isJobTrigger(['trigger' => true, 'runtemplateId' => 7], 7));
        $this->assertTrue(FlowRepository::isJobTrigger(['trigger' => 'true', 'runtemplate_id' => '7'], 7));
    }

    public function testNoTriggerWithoutFlagOrOnOtherRunTemplate(): void
    {
        $this->assertFalse(FlowRepository::isJobTrigger(['runtemplateId' => 7], 7));
        $this->assertFalse(FlowRepository::isJobTrigger(['trigger' => false, 'runtemplateId' => 7], 7));
        $this->assertFalse(FlowRepository::isJobTrigger(['trigger' => 'false', 'runtemplateId' => 7], 7));
        $this->assertFalse(FlowRepository::isJobTrigger(['trigger' => true, 'runtemplateId' => 8], 7));
    }
}
