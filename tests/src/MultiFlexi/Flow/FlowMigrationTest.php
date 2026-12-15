<?php

declare(strict_types=1);

namespace Test\MultiFlexi\Flow;

use MultiFlexi\Flow\FlowMigration;
use PHPUnit\Framework\TestCase;

/**
 * @covers \MultiFlexi\Flow\FlowMigration
 */
final class FlowMigrationTest extends TestCase
{
    public function testBuildPayloadWiresTriggerMapTarget(): void
    {
        $p = FlowMigration::buildPayload(['id' => 4, 'runtemplate_source_id' => 7, 'runtemplate_id' => 8, 'env_mapping' => '{"INPUT":"@file:invoices"}']);
        $this->assertSame('migrated-event-rule-4', $p['nodered_tab_id']);
        $this->assertTrue($p['nodes'][0]['trigger']);
        $this->assertSame(7, $p['nodes'][0]['runtemplateId']);
        $this->assertSame(['INPUT' => '@file:invoices'], $p['nodes'][1]['env_mapping']);
        $this->assertSame(8, $p['nodes'][2]['runtemplateId']);
        $this->assertCount(2, $p['wires']);
    }

    public function testToNodeRedBuildsTabAndPorts(): void
    {
        $flow = ['id' => 3, 'name' => 'F', 'enabled' => 1, 'nodered_tab_id' => 'tabX',
            'nodes' => [
                ['nr_node_id' => 'a', 'type' => 'multiflexi-runtemplate', 'name' => '', 'config' => '{"runtemplateId":7}', 'x' => 10, 'y' => 20],
                ['nr_node_id' => 'b', 'type' => 'multiflexi-runtemplate', 'name' => '', 'config' => '{"runtemplateId":8}', 'x' => 30, 'y' => 20],
            ],
            'wires' => [['from_nr_node_id' => 'a', 'from_port' => 1, 'to_nr_node_id' => 'b', 'to_port' => 0]],
        ];
        $nr = FlowMigration::toNodeRed($flow);
        $this->assertSame('tab', $nr[0]['type']);
        $this->assertSame([[], ['b']], $nr[1]['wires']);
        $this->assertSame('tabX', $nr[1]['z']);
        $this->assertSame(7, $nr[1]['runtemplateId']);
    }
}
