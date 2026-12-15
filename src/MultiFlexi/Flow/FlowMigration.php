<?php

declare(strict_types=1);

/**
 * This file is part of the MultiFlexi package
 *
 * https://multiflexi.eu/
 *
 * (c) Vítězslav Dvořák <http://vitexsoftware.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace MultiFlexi\Flow;

use MultiFlexi\EventRule;

/**
 * Converts job-chaining event rules (RunTemplate A finished -> RunTemplate B) to flows.
 *
 * Each rule becomes a flow "trigger RT A -> map -> RT B" with the synthetic Node-RED
 * tab id "migrated-event-rule-<id>". The old rule is disabled, never deleted.
 *
 * Note: event rules can fan out (one target job per element of a list-valued selector).
 * Flows do not; such rules must keep running through the legacy JobChainProcessor.
 *
 * @author Vítězslav Dvořák <info@vitexsoftware.cz>
 */
final class FlowMigration
{
    public const TAB_PREFIX = 'migrated-event-rule-';

    public function __construct(private readonly FlowRepository $repository = new FlowRepository()) {}

    /**
     * Build the deploy payload for one job-chaining rule row.
     *
     * @param array<string, mixed> $rule event_rule row
     *
     * @return array<string, mixed>
     */
    public static function buildPayload(array $rule): array
    {
        $id = (int) $rule['id'];
        $mapping = $rule['env_mapping'] ?? [];
        $mapping = \is_string($mapping) ? (json_decode($mapping, true) ?: []) : (array) $mapping;
        $src = (int) $rule['runtemplate_source_id'];
        $dst = (int) $rule['runtemplate_id'];
        $a = 'mer'.$id.'-a';
        $m = 'mer'.$id.'-m';
        $b = 'mer'.$id.'-b';

        return [
            'nodered_tab_id' => self::TAB_PREFIX.$id,
            'name' => sprintf('Migrated event rule #%d (RT #%d → RT #%d)', $id, $src, $dst),
            'enabled' => true,
            'nodes' => [
                ['id' => $a, 'type' => 'multiflexi-runtemplate', 'name' => '', 'x' => 120, 'y' => 100, 'runtemplateId' => $src, 'trigger' => true],
                ['id' => $m, 'type' => 'multiflexi-map', 'name' => '', 'x' => 340, 'y' => 100, 'env_mapping' => $mapping, 'sourceRuntemplateId' => $src, 'targetRuntemplateId' => $dst],
                ['id' => $b, 'type' => 'multiflexi-runtemplate', 'name' => '', 'x' => 560, 'y' => 100, 'runtemplateId' => $dst, 'trigger' => false],
            ],
            'wires' => [
                ['from' => $a, 'from_port' => 0, 'to' => $m, 'to_port' => 0],
                ['from' => $m, 'from_port' => 0, 'to' => $b, 'to_port' => 0],
            ],
        ];
    }

    /**
     * Migrate every enabled job-chaining rule.
     *
     * @return list<array{rule_id: int, status: string, flow_id: ?int, message: string}> report rows;
     *                                                                                     status is one of created, would-create, exists, error
     */
    /**
     * @param list<int> $runtemplateIds
     *
     * @return list<int> company ids in the order of the ids; missing templates are omitted
     */
    private function companyIds(array $runtemplateIds): array
    {
        $pdo = $this->repository->getPdo();
        $out = [];

        foreach ($runtemplateIds as $id) {
            $stmt = $pdo->prepare('SELECT company_id FROM runtemplate WHERE id = ?');
            $stmt->execute([$id]);
            $company = $stmt->fetchColumn();

            if ($company !== false && $company !== null) {
                $out[] = (int) $company;
            }
        }

        return $out;
    }

    public function migrate(bool $dryRun = true): array
    {
        $rows = (new EventRule())->listingQuery()
            ->where('runtemplate_source_id IS NOT NULL')
            ->where('enabled', true)
            ->orderBy('id ASC')
            ->fetchAll();
        $report = [];

        foreach ($rows as $rule) {
            $ruleId = (int) $rule['id'];
            $tab = self::TAB_PREFIX.$ruleId;

            if ($this->repository->findByNoderedTabId($tab) !== null) {
                $report[] = ['rule_id' => $ruleId, 'status' => 'exists', 'flow_id' => (int) $this->repository->findByNoderedTabId($tab)['id'], 'message' => 'Flow already exists; rule left unchanged'];

                continue;
            }

            if (empty($rule['runtemplate_id'])) {
                $report[] = ['rule_id' => $ruleId, 'status' => 'error', 'flow_id' => null, 'message' => 'Rule has no target RunTemplate'];

                continue;
            }

            $companies = $this->companyIds([(int) $rule['runtemplate_source_id'], (int) $rule['runtemplate_id']]);

            if (\count(array_unique($companies)) !== 1 || \count($companies) !== 2) {
                $report[] = ['rule_id' => $ruleId, 'status' => 'error', 'flow_id' => null, 'message' => 'Source and target RunTemplates belong to different companies (or do not exist); not migrated'];

                continue;
            }

            if ($dryRun) {
                $report[] = ['rule_id' => $ruleId, 'status' => 'would-create', 'flow_id' => null, 'message' => sprintf('RT #%d -> RT #%d', $rule['runtemplate_source_id'], $rule['runtemplate_id'])];

                continue;
            }

            try {
                $flow = $this->repository->syncFromDeploy(self::buildPayload($rule) + ['company_id' => (int) $companies[0]]);
                $engine = new EventRule($ruleId);
                $engine->updateToSQL(['id' => $ruleId, 'enabled' => 0]);
                $report[] = ['rule_id' => $ruleId, 'status' => 'created', 'flow_id' => (int) ($flow['id'] ?? 0), 'message' => 'Rule disabled'];
            } catch (\Throwable $e) {
                $report[] = ['rule_id' => $ruleId, 'status' => 'error', 'flow_id' => null, 'message' => $e->getMessage()];
            }
        }

        return $report;
    }

    /**
     * Convert a stored flow (FlowProvenance::flowDetail) to a Node-RED import array (tab + nodes).
     *
     * @param array<string, mixed> $flow
     *
     * @return list<array<string, mixed>>
     */
    public static function toNodeRed(array $flow): array
    {
        $tabId = (string) ($flow['nodered_tab_id'] ?? 'flow-'.$flow['id']);
        $out = [['id' => $tabId, 'type' => 'tab', 'label' => (string) $flow['name'], 'disabled' => !(bool) $flow['enabled'], 'info' => 'Imported from MultiFlexi flow #'.$flow['id']]];
        $wiresByNode = [];

        foreach ($flow['wires'] ?? [] as $wire) {
            $port = (int) $wire['from_port'];

            if ($port < 0 || $port > 255) {
                continue; // rows are validated on deploy; never allocate from an out-of-range port
            }

            $wiresByNode[$wire['from_nr_node_id']][$port][] = $wire['to_nr_node_id'];
        }

        foreach ($flow['nodes'] ?? [] as $node) {
            $config = $node['config'] ?? [];
            $config = \is_string($config) ? json_decode($config, true) : $config;
            $ports = $wiresByNode[$node['nr_node_id']] ?? [];
            $count = $ports === [] ? 1 : max(array_keys($ports)) + 1;
            $count = $node['type'] === 'multiflexi-runtemplate' ? max(2, $count) : $count;
            $wires = [];

            for ($i = 0; $i < $count; ++$i) {
                $wires[] = $ports[$i] ?? [];
            }

            $out[] = array_merge(\is_array($config) ? $config : [], [
                'id' => $node['nr_node_id'],
                'type' => $node['type'],
                'z' => $tabId,
                'name' => (string) ($node['name'] ?? ''),
                'x' => (int) ($node['x'] ?? 100),
                'y' => (int) ($node['y'] ?? 100),
                'wires' => $wires,
            ]);
        }

        return $out;
    }
}
