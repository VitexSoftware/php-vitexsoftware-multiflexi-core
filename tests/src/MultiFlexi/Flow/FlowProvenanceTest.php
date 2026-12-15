<?php

declare(strict_types=1);

namespace Test\MultiFlexi\Flow;

use MultiFlexi\Flow\FlowGraphSvg;
use MultiFlexi\Flow\FlowProvenance;
use PHPUnit\Framework\TestCase;

/**
 * @covers \MultiFlexi\Flow\FlowGraphSvg
 * @covers \MultiFlexi\Flow\FlowProvenance
 */
final class FlowProvenanceTest extends TestCase
{
    private \PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = new \PDO('sqlite::memory:');
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('CREATE TABLE flow (id INTEGER PRIMARY KEY, name TEXT, company_id INT, enabled INT, nodered_tab_id TEXT, current_version_id INT)');
        $this->pdo->exec('CREATE TABLE flow_node (id INTEGER PRIMARY KEY, flow_version_id INT, nr_node_id TEXT, type TEXT, name TEXT, config TEXT, x INT, y INT)');
        $this->pdo->exec('CREATE TABLE flow_wire (id INTEGER PRIMARY KEY, flow_version_id INT, from_nr_node_id TEXT, from_port INT, to_nr_node_id TEXT, to_port INT)');
        $this->pdo->exec('CREATE TABLE flow_run (id INTEGER PRIMARY KEY, flow_id INT, flow_version_id INT, status TEXT, started TEXT, finished TEXT)');
        $this->pdo->exec('CREATE TABLE flow_run_step (id INTEGER PRIMARY KEY, flow_run_id INT, nr_node_id TEXT, status TEXT, output_port INT, job_id INT, error TEXT)');
        $this->pdo->exec('CREATE TABLE job (id INTEGER PRIMARY KEY, source_job_id INT, flow_run_id INT, flow_step_id INT, exitcode INT, runtemplate_id INT)');

        $this->pdo->exec("INSERT INTO flow VALUES (1,'Pipeline',10,1,'tab1',5),(2,'Other',20,1,'tab2',6)");
        $this->pdo->exec("INSERT INTO flow_node VALUES
            (1,5,'a','multiflexi-runtemplate','A','{\"runtemplateId\":7,\"trigger\":true}',100,50),
            (2,5,'m','multiflexi-map','','{}',250,50),
            (3,5,'b','multiflexi-runtemplate','B','{\"runtemplateId\":8}',400,50),
            (4,6,'x','multiflexi-runtemplate','X','{\"runtemplateId\":9}',100,50)");
        $this->pdo->exec("INSERT INTO flow_wire VALUES (1,5,'a',0,'m',0),(2,5,'m',0,'b',0)");
        $this->pdo->exec("INSERT INTO flow_run VALUES (1,1,5,'running','2026-01-01 10:00:00',NULL)");
        $this->pdo->exec("INSERT INTO flow_run_step VALUES (1,1,'b','waiting_job',0,102,NULL)");
        $this->pdo->exec('INSERT INTO job VALUES (101,NULL,NULL,NULL,0,7),(102,101,1,1,0,8),(103,NULL,NULL,NULL,0,1)');
    }

    public function testForJobReportsFlowAndSource(): void
    {
        $info = (new FlowProvenance($this->pdo))->forJob(102);
        $this->assertSame(1, $info['flow_id']);
        $this->assertSame(1, $info['flow_run_id']);
        $this->assertSame(101, $info['source_job_id']);
        $this->assertSame([], $info['passed_to']);
    }

    public function testForJobListsJobsPassedOn(): void
    {
        $this->assertSame([102], (new FlowProvenance($this->pdo))->forJob(101)['passed_to']);
    }

    public function testForUnrelatedJobIsNull(): void
    {
        $this->assertNull((new FlowProvenance($this->pdo))->forJob(103));
    }

    public function testFlowsForRunTemplateWalksThroughMapNode(): void
    {
        $flows = (new FlowProvenance($this->pdo))->flowsForRunTemplate(7);
        $this->assertCount(1, $flows);
        $this->assertTrue($flows[0]['trigger']);
        $this->assertSame([8], $flows[0]['successors']);
        $this->assertSame([], (new FlowProvenance($this->pdo))->flowsForRunTemplate(99));
    }

    public function testCompanyFilteringOnListAndDetail(): void
    {
        $p = new FlowProvenance($this->pdo);
        $this->assertCount(2, $p->listFlows(null));
        $this->assertSame([1], array_map('intval', array_column($p->listFlows([10]), 'id')));
        $this->assertSame([], $p->listFlows([]));
        $this->assertNull($p->flowDetail(2, [10]));
        $this->assertCount(3, $p->flowDetail(1, [10])['nodes']);
    }

    public function testRunsAndSteps(): void
    {
        $p = new FlowProvenance($this->pdo);
        $this->assertSame(1, (int) $p->recentRuns(1)[0]['steps']);
        $this->assertSame(102, (int) $p->runSteps(1)[0]['job_id']);
    }

    public function testSvgEscapesLabelsAndIsWellFormed(): void
    {
        $svg = FlowGraphSvg::render((new FlowProvenance($this->pdo))->flowDetail(1, null), ['a' => 'completed']);
        $this->assertNotFalse(simplexml_load_string($svg));
        $evil = FlowGraphSvg::render(['nodes' => [['nr_node_id' => 'n', 'type' => 't', 'name' => '<script>', 'x' => 1, 'y' => 1]], 'wires' => []]);
        $this->assertStringNotContainsString('<script>', $evil);
    }
}
