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
 * Renders the nodes and wires of a flow (as returned by FlowProvenance::flowDetail) as read-only inline SVG.
 *
 * @author Vítězslav Dvořák <info@vitexsoftware.cz>
 */
final class FlowGraphSvg
{
    private const NODE_W = 150;
    private const NODE_H = 34;

    /**
     * @param array<string, mixed>      $flow
     * @param array<string, string>     $stepStatus nr_node_id => step status, to colour nodes of a run
     */
    public static function render(array $flow, array $stepStatus = []): string
    {
        $nodes = $flow['nodes'] ?? [];

        if ($nodes === []) {
            return '';
        }

        $pos = [];
        $maxX = 0;
        $maxY = 0;

        foreach ($nodes as $i => $node) {
            $x = (int) ($node['x'] ?? 0) ?: 60 + ($i % 5) * 180;
            $y = (int) ($node['y'] ?? 0) ?: 40 + intdiv($i, 5) * 70;
            $pos[$node['nr_node_id']] = [$x, $y];
            $maxX = max($maxX, $x);
            $maxY = max($maxY, $y);
        }

        $svg = sprintf(
            '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 %d %d" style="width:100%%;max-height:480px;background:#fafafa;border:1px solid #ddd" role="img" aria-label="Flow graph">',
            $maxX + self::NODE_W, $maxY + 2 * self::NODE_H,
        );
        $svg .= '<defs><marker id="mfarrow" markerWidth="8" markerHeight="8" refX="7" refY="4" orient="auto"><path d="M0,0 L8,4 L0,8 z" fill="#777"/></marker></defs>';

        foreach ($flow['wires'] ?? [] as $wire) {
            if (!isset($pos[$wire['from_nr_node_id']], $pos[$wire['to_nr_node_id']])) {
                continue;
            }

            [$x1, $y1] = $pos[$wire['from_nr_node_id']];
            [$x2, $y2] = $pos[$wire['to_nr_node_id']];
            $y1 += (int) $wire['from_port'] * 8;
            $svg .= sprintf(
                '<path d="M%d,%d C%d,%d %d,%d %d,%d" fill="none" stroke="#777" stroke-width="1.5" marker-end="url(#mfarrow)"/>',
                $x1 + self::NODE_W / 2, $y1, $x1 + self::NODE_W / 2 + 50, $y1, $x2 - self::NODE_W / 2 - 50, $y2, $x2 - self::NODE_W / 2, $y2,
            );
        }

        $colours = ['completed' => '#c8f0c8', 'failed' => '#f4b6b6', 'waiting_job' => '#bcd6f7', 'waiting_delay' => '#bcd6f7', 'ready' => '#fff2b3', 'skipped' => '#e5e5e5'];

        foreach ($nodes as $node) {
            [$x, $y] = $pos[$node['nr_node_id']];
            $fill = $colours[$stepStatus[$node['nr_node_id']] ?? ''] ?? '#ffffff';
            $label = $node['name'] !== null && $node['name'] !== '' ? $node['name'] : preg_replace('/^multiflexi-/', '', (string) $node['type']);
            $svg .= sprintf(
                '<rect x="%d" y="%d" width="%d" height="%d" rx="5" fill="%s" stroke="#555"/><text x="%d" y="%d" font-size="12" text-anchor="middle" font-family="sans-serif">%s</text>',
                $x - self::NODE_W / 2, $y - self::NODE_H / 2, self::NODE_W, self::NODE_H, $fill,
                $x, $y + 4, htmlspecialchars(mb_strimwidth((string) $label, 0, 22, '…'), \ENT_QUOTES),
            );
        }

        return $svg.'</svg>';
    }
}
