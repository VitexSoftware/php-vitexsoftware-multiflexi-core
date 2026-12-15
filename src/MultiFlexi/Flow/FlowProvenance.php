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

/**
 * Read-only queries showing how jobs, RunTemplates and flows relate.
 *
 * Shared by the web UIs, the TUI and the API so that all of them present the
 * same provenance.
 *
 * @author Vítězslav Dvořák <info@vitexsoftware.cz>
 */
final class FlowProvenance
{
    public function __construct(private readonly \PDO $pdo)
    {
    }

    /**
     * Companies whose flows a user may see; null means all (admin / super_admin).
     *
     * @return null|list<int>
     */
    public function visibleCompanyIds(int $userId): ?array
    {
        if ((new \MultiFlexi\Rbac())->userHasRole($userId, ['admin', 'super_admin'])) {
            return null;
        }

        $stmt = $this->pdo->prepare('SELECT DISTINCT company_id FROM company_user WHERE user_id = ?');
        $stmt->execute([$userId]);

        return array_values(array_filter(array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN))));
    }

    /**
     * Flows with their newest run, filtered by visible companies.
     *
     * @param null|list<int> $companyIds null = all
     *
     * @return list<array<string, mixed>>
     */
    public function listFlows(?array $companyIds): array
    {
        if ($companyIds === []) {
            return [];
        }

        $sql = 'SELECT f.id, f.name, f.company_id, f.enabled, f.nodered_tab_id, f.current_version_id, '
            .'(SELECT MAX(r.id) FROM flow_run r WHERE r.flow_id = f.id) AS last_run_id, '
            .'(SELECT r.status FROM flow_run r WHERE r.flow_id = f.id ORDER BY r.id DESC LIMIT 1) AS last_status '
            .'FROM flow f';
        $params = [];

        if ($companyIds !== null) {
            $sql .= ' WHERE f.company_id IN ('.implode(',', array_fill(0, \count($companyIds), '?')).')';
            $params = $companyIds;
        }

        $stmt = $this->pdo->prepare($sql.' ORDER BY f.id DESC');
        $stmt->execute($params);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * One flow with the nodes and wires of its current version, or null when missing or not visible.
     *
     * @param null|list<int> $companyIds null = all
     *
     * @return null|array<string, mixed>
     */
    public function flowDetail(int $flowId, ?array $companyIds): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM flow WHERE id = ?');
        $stmt->execute([$flowId]);
        $flow = $stmt->fetch(\PDO::FETCH_ASSOC);

        if (!$flow || ($companyIds !== null && !\in_array((int) $flow['company_id'], $companyIds, true))) {
            return null;
        }

        $versionId = (int) ($flow['current_version_id'] ?? 0);
        $nodes = $this->pdo->prepare('SELECT nr_node_id, type, name, config, x, y FROM flow_node WHERE flow_version_id = ? ORDER BY id ASC');
        $nodes->execute([$versionId]);
        $wires = $this->pdo->prepare('SELECT from_nr_node_id, from_port, to_nr_node_id, to_port FROM flow_wire WHERE flow_version_id = ? ORDER BY id ASC');
        $wires->execute([$versionId]);
        $flow['nodes'] = $nodes->fetchAll(\PDO::FETCH_ASSOC);
        $flow['wires'] = $wires->fetchAll(\PDO::FETCH_ASSOC);

        return $flow;
    }

    /**
     * Where a job came from and what it triggered.
     *
     * @return null|array{flow_id: ?int, flow_name: ?string, flow_run_id: ?int, node_id: ?string, node_name: ?string, source_job_id: ?int, passed_to: list<int>}
     *                    null when the job is unrelated to any flow or job chain
     */
    public function forJob(int $jobId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT source_job_id, flow_run_id, flow_step_id FROM job WHERE id = ?');
        $stmt->execute([$jobId]);
        $job = $stmt->fetch(\PDO::FETCH_ASSOC);

        if (!$job) {
            return null;
        }

        $stmt = $this->pdo->prepare('SELECT id FROM job WHERE source_job_id = ? ORDER BY id ASC');
        $stmt->execute([$jobId]);
        $passedTo = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));

        $result = [
            'flow_id' => null,
            'flow_name' => null,
            'flow_run_id' => $job['flow_run_id'] !== null ? (int) $job['flow_run_id'] : null,
            'node_id' => null,
            'node_name' => null,
            'source_job_id' => $job['source_job_id'] !== null ? (int) $job['source_job_id'] : null,
            'passed_to' => $passedTo,
        ];

        if ($result['flow_run_id'] !== null) {
            $stmt = $this->pdo->prepare(
                'SELECT f.id, f.name, fr.flow_version_id FROM flow_run fr INNER JOIN flow f ON f.id = fr.flow_id WHERE fr.id = ?',
            );
            $stmt->execute([$result['flow_run_id']]);
            $flow = $stmt->fetch(\PDO::FETCH_ASSOC);

            if ($flow) {
                $result['flow_id'] = (int) $flow['id'];
                $result['flow_name'] = (string) $flow['name'];

                if ($job['flow_step_id'] !== null) {
                    $stmt = $this->pdo->prepare(
                        'SELECT s.nr_node_id, n.name FROM flow_run_step s '
                        .'LEFT JOIN flow_node n ON n.flow_version_id = ? AND n.nr_node_id = s.nr_node_id WHERE s.id = ?',
                    );
                    $stmt->execute([(int) $flow['flow_version_id'], (int) $job['flow_step_id']]);
                    $step = $stmt->fetch(\PDO::FETCH_ASSOC);

                    if ($step) {
                        $result['node_id'] = (string) $step['nr_node_id'];
                        $result['node_name'] = $step['name'] !== null && $step['name'] !== '' ? (string) $step['name'] : null;
                    }
                }
            }
        }

        if ($result['flow_run_id'] === null && $result['source_job_id'] === null && $passedTo === []) {
            return null;
        }

        return $result;
    }

    /**
     * Enabled flows whose current version contains the RunTemplate.
     *
     * @return list<array{flow_id: int, name: string, enabled: bool, trigger: bool, predecessors: list<int>, successors: list<int>}>
     *                                                                                                                              predecessors/successors are RunTemplate ids wired directly before/after (through map/switch nodes)
     */
    public function flowsForRunTemplate(int $runtemplateId): array
    {
        $stmt = $this->pdo->query(
            'SELECT f.id, f.name, f.enabled, f.current_version_id FROM flow f WHERE f.current_version_id IS NOT NULL ORDER BY f.id ASC',
        );
        $result = [];

        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $flow) {
            $versionId = (int) $flow['current_version_id'];
            $nodes = $this->pdo->prepare('SELECT nr_node_id, type, config FROM flow_node WHERE flow_version_id = ?');
            $nodes->execute([$versionId]);
            $byId = [];
            $mine = [];

            foreach ($nodes->fetchAll(\PDO::FETCH_ASSOC) as $node) {
                $config = json_decode((string) $node['config'], true);
                $config = \is_array($config) ? $config : [];
                $byId[$node['nr_node_id']] = ['type' => $node['type'], 'rt' => $this->runtemplateIdOf($node['type'], $config), 'config' => $config];

                if ($byId[$node['nr_node_id']]['rt'] === $runtemplateId) {
                    $mine[] = $node['nr_node_id'];
                }
            }

            if ($mine === []) {
                continue;
            }

            $wires = $this->pdo->prepare('SELECT from_nr_node_id, to_nr_node_id FROM flow_wire WHERE flow_version_id = ?');
            $wires->execute([$versionId]);
            $edges = $wires->fetchAll(\PDO::FETCH_ASSOC);
            $trigger = false;
            $pred = [];
            $succ = [];

            foreach ($mine as $nodeId) {
                $trigger = $trigger || !empty($byId[$nodeId]['config']['trigger']);
                $pred = array_merge($pred, $this->reach($nodeId, $edges, $byId, true));
                $succ = array_merge($succ, $this->reach($nodeId, $edges, $byId, false));
            }

            $result[] = [
                'flow_id' => (int) $flow['id'],
                'name' => (string) $flow['name'],
                'enabled' => (bool) $flow['enabled'],
                'trigger' => $trigger,
                'predecessors' => array_values(array_unique($pred)),
                'successors' => array_values(array_unique($succ)),
            ];
        }

        return $result;
    }

    /**
     * Newest runs of a flow with their step counts.
     *
     * @return list<array<string, mixed>>
     */
    public function recentRuns(int $flowId, int $limit = 20): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT fr.id, fr.status, fr.started, fr.finished, '
            .'(SELECT COUNT(*) FROM flow_run_step s WHERE s.flow_run_id = fr.id) AS steps, '
            .'(SELECT COUNT(*) FROM flow_run_step s WHERE s.flow_run_id = fr.id AND s.status = \'failed\') AS failed_steps '
            .'FROM flow_run fr WHERE fr.flow_id = ? ORDER BY fr.id DESC LIMIT '.max(1, $limit),
        );
        $stmt->execute([$flowId]);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Steps of one run joined with their jobs.
     *
     * @return list<array<string, mixed>>
     */
    public function runSteps(int $flowRunId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT s.id, s.nr_node_id, n.name AS node_name, n.type AS node_type, s.status, s.output_port, s.job_id, s.error, '
            .'j.exitcode, j.runtemplate_id '
            .'FROM flow_run_step s INNER JOIN flow_run fr ON fr.id = s.flow_run_id '
            .'LEFT JOIN flow_node n ON n.flow_version_id = fr.flow_version_id AND n.nr_node_id = s.nr_node_id '
            .'LEFT JOIN job j ON j.id = s.job_id WHERE s.flow_run_id = ? ORDER BY s.id ASC',
        );
        $stmt->execute([$flowRunId]);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function runtemplateIdOf(string $type, array $config): ?int
    {
        if ($type !== 'multiflexi-runtemplate') {
            return null;
        }

        $id = (int) ($config['runtemplateId'] ?? $config['runtemplate_id'] ?? 0);

        return $id > 0 ? $id : null;
    }

    /**
     * RunTemplate ids reachable from a node, walking through non-RunTemplate nodes (map, switch, delay).
     *
     * @param list<array<string, string>>                          $edges
     * @param array<string, array{type: string, rt: ?int, config: array}> $byId
     *
     * @return list<int>
     */
    private function reach(string $start, array $edges, array $byId, bool $backwards): array
    {
        $found = [];
        $seen = [$start => true];
        $queue = [$start];

        while ($queue !== []) {
            $current = array_shift($queue);

            foreach ($edges as $edge) {
                $from = $backwards ? $edge['to_nr_node_id'] : $edge['from_nr_node_id'];
                $to = $backwards ? $edge['from_nr_node_id'] : $edge['to_nr_node_id'];

                if ($from !== $current || isset($seen[$to])) {
                    continue;
                }

                $seen[$to] = true;

                if (($byId[$to]['rt'] ?? null) !== null) {
                    $found[] = $byId[$to]['rt'];
                } else {
                    $queue[] = $to;
                }
            }
        }

        return $found;
    }
}
