<?php

declare(strict_types=1);

namespace Vaulter\Ai\Sheets\Read;

use Illuminate\Contracts\Config\Repository;
use stdClass;
use Vaulter\Ai\Core\Contracts\EstimateSource;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\EstimateEvidence;
use Vaulter\Ai\Core\Data\Marker;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Sheets\Host\SheetDocumentAccess;
use Vaulter\Ai\Sheets\Host\WorkbookProblemMapper;
use Vaulter\Documents\Data\Documents\DocumentMetadata;

/** Compare line totals in whole units, scoped strictly to the supplied row IDs. */
final readonly class EstimateComparison implements EstimateSource
{
    public function __construct(private SheetDocumentAccess $access, private Repository $config) {}

    public function compare(CallContext $context, array $selector): EstimateEvidence
    {
        $strings = [];
        foreach (['resource_id', 'sheet_id', 'table_id', 'row_id', 'column_id', 'quantity_column_id', 'before_revision_id', 'revision_id'] as $name) {
            $strings[$name] = self::id($selector[$name] ?? null);
        }
        $id = $strings['resource_id'];
        $rowsRaw = $selector['row_ids'] ?? null;
        $changed = $strings['row_id'];
        $columns = [$strings['quantity_column_id'], $strings['column_id']];
        $limit = $this->config->get('vaulter-ai.limits.read_max_rows', 20);
        if (! is_array($rowsRaw) || ! array_is_list($rowsRaw) || ! in_array($changed, $rowsRaw, true)
            || $columns[0] === $columns[1] || $strings['before_revision_id'] === $strings['revision_id']) {
            throw OfficeException::invalidInput();
        }
        if (count($rowsRaw) > (is_int($limit) && $limit > 0 ? $limit : 20)) {
            throw OfficeException::limitExceeded();
        }
        $rows = [];
        foreach ($rowsRaw as $row) {
            $rows[] = self::id($row);
        }
        if (count(array_unique($rows)) !== count($rows)) {
            throw OfficeException::invalidInput();
        }
        $entry = $this->access->resource($context, $id);
        $snapshots = $this->access->drive($context, $entry)->extension(DriveEstimateSnapshots::class);
        $expected = [
            'sheet_id' => $strings['sheet_id'], 'table_id' => $strings['table_id'],
            'row_ids' => $rows, 'column_ids' => $columns,
        ];
        $before = $this->snapshot($snapshots, $id, $expected, $strings['before_revision_id']);
        $after = $this->snapshot($snapshots, $id, $expected, $strings['revision_id']);
        $meta = WorkbookProblemMapper::call(fn (): ?DocumentMetadata => $this->access->metadata($context, $entry));
        $marker = $after['marker'];
        if ($meta === null || $marker->generation !== $meta->generation || $marker->position !== $meta->stateVersion
            || $marker->generation !== $before['marker']->generation || $marker->position <= $before['marker']->position) {
            throw OfficeException::scopeChanged();
        }

        $oldTotal = $total = 0;
        foreach ($rows as $row) {
            [$quantity, $oldPrice] = $before['values'][$row];
            [$count, $price] = $after['values'][$row];
            if ($quantity !== $count || ($row !== $changed && $oldPrice !== $price)) {
                throw OfficeException::scopeChanged('The selected changes cannot be attributed to one price.');
            }
            $oldTotal = self::number($oldTotal + $quantity * $oldPrice);
            $total = self::number($total + $quantity * $price);
        }
        if ($total === $oldTotal) {
            throw OfficeException::preconditionFailed('The selected total did not change.');
        }

        [$quantity, $oldPrice] = $before['values'][$changed];
        $price = $after['values'][$changed][1];
        $difference = $total - $oldTotal;
        $delta = $price - $oldPrice;
        $body = sprintf(
            'Сумма по выбранным строкам изменилась с %d до %d (%+d). Статья «%s», цена за единицу с %d до %d. %d × (%+d) = %+d.',
            $oldTotal, $total, $difference, $changed, $oldPrice, $price, $quantity, $delta, $difference,
        );

        return new EstimateEvidence($body, [
            'kind' => 'sheet_ref', 'resource_id' => $id,
            'sheet_id' => $strings['sheet_id'], 'table_id' => $strings['table_id'],
            'row_id' => $changed, 'column_id' => $columns[1],
            'revision_marker' => $marker->toArray(), 'display_value' => $after['displays'][$changed] ?? (string) $price,
            'revision_id' => $strings['revision_id'], 'calculated_position' => $marker->position,
            'value_digest' => $after['digest'],
            'comparison' => [
                'before_revision_id' => $strings['before_revision_id'],
                'before_calculated_position' => $before['marker']->position,
                'before_value_digest' => $before['digest'],
                'row_ids' => $rows, 'quantity_column_id' => $columns[0],
                'quantity' => $quantity, 'before_price' => $oldPrice, 'price' => $price,
                'before_total' => $oldTotal, 'total' => $total, 'difference' => $difference,
            ],
        ]);
    }

    /**
     * @param  array{sheet_id:string,table_id:string,row_ids:list<string>,column_ids:list<string>}  $expected
     * @return array{marker:Marker,digest:string,values:array<string,list<int>>,displays:array<string,string>}
     */
    private function snapshot(DriveEstimateSnapshots $reader, string $id, array $expected, string $revision): array
    {
        $snapshot = WorkbookProblemMapper::call(fn (): array => $reader->read(
            $id, $expected['table_id'], $expected['row_ids'], $expected['column_ids'], $revision,
        ), 'scope_changed');
        $marker = WorkbookProblemMapper::marker($snapshot['marker'] ?? null);
        $cells = $snapshot['cells'] ?? null;
        $digest = $snapshot['value_digest'] ?? null;
        if (($snapshot['kind'] ?? null) !== 'sheets.workbook_revision' || ($snapshot['status'] ?? null) !== 'resolved'
            || ($snapshot['pinned'] ?? null) !== true || ($snapshot['revision_id'] ?? null) !== $revision
            || ($snapshot['node_id'] ?? null) !== $id || ($snapshot['selector'] ?? null) !== $expected
            || ($snapshot['calculation_state'] ?? null) !== 'calculated' || ($snapshot['calculated_position'] ?? null) !== $marker->position
            || ! is_string($digest) || preg_match('/^[a-f0-9]{64}$/D', $digest) !== 1
            || ! is_array($cells) || ! array_is_list($cells) || count($cells) !== count($expected['row_ids']) * 2) {
            throw OfficeException::scopeChanged();
        }
        $values = $displays = [];
        $offset = 0;
        foreach ($expected['row_ids'] as $row) {
            foreach ($expected['column_ids'] as $column) {
                $cell = $cells[$offset++];
                if (! $cell instanceof stdClass || ($cell->row_id ?? null) !== $row || ($cell->column_id ?? null) !== $column
                    || ($cell->calc_error ?? null) !== null) {
                    throw OfficeException::scopeChanged();
                }
                $values[$row][] = self::number($cell->value ?? null);
                if ($column === $expected['column_ids'][1] && is_string($cell->display_text ?? null)) {
                    $displays[$row] = $cell->display_text;
                }
            }
        }

        return ['marker' => $marker, 'digest' => $digest, 'values' => $values, 'displays' => $displays];
    }

    private static function id(mixed $id): string
    {
        if (! is_string($id) || $id === '' || strlen($id) > 255 || ! mb_check_encoding($id, 'UTF-8')) {
            throw OfficeException::invalidInput();
        }

        return $id;
    }

    private static function number(mixed $value): int
    {
        if ((! is_int($value) && ! is_float($value)) || ! is_finite($value) || $value < 0
            || $value > Marker::MAX_SAFE_INTEGER || (float) (int) $value !== (float) $value) {
            throw OfficeException::unsupportedContent('Use whole non-negative quantities and prices in a common unit.');
        }

        return (int) $value;
    }
}
