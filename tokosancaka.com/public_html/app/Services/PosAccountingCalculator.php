<?php

namespace App\Services;

/**
 * Kalkulator pajak/HPP untuk transaksi POS.
 *
 * Semua harga dianggap sudah termasuk PPN (harga yang dibayar konsumen).
 * PPN ditarik dari bagian penjualan yang Kena Pajak (BKP) dengan
 * ekstraksi: ppn = neto * 11% / 111%, bukan neto * 11%.
 */
class PosAccountingCalculator
{
    public const PPN_RATE = 0.11;

    /**
     * @param array $items Item checkout. Setiap item: id, qty, price, taxable (optional), cost_price (optional).
     * @param float|null $subtotal Subtotal sebelum diskon. Default: sum(price * qty).
     * @param float $discount Diskon order-level.
     * @return array
     */
    public function calculate(array $items, ?float $subtotal = null, float $discount = 0): array
    {
        $normalized = [];
        $sumGross = 0.0;

        foreach (array_values($items) as $index => $item) {
            $qty = max(0, (int) ($item['qty'] ?? $item['quantity'] ?? 0));
            $price = round((float) ($item['price'] ?? 0), 2);
            $lineGross = round($price * $qty, 2);
            $sumGross = round($sumGross + $lineGross, 2);

            $normalized[] = [
                'index' => $index,
                'id' => $item['id'] ?? null,
                'qty' => $qty,
                'price' => $price,
                'line_gross' => $lineGross,
                'taxable' => (bool) ($item['taxable'] ?? true),
                'cost_price' => round((float) ($item['cost_price'] ?? 0), 2),
                'discount_allocated' => 0.0,
                'net_amount' => 0.0,
                'ppn_amount' => 0.0,
            ];
        }

        $subtotal = $subtotal === null ? $sumGross : round((float) $subtotal, 2);
        $discount = round(max(0, min($discount, $subtotal)), 2);
        $remainingDiscount = $discount;
        $lastIndex = count($normalized) - 1;

        foreach ($normalized as $i => &$row) {
            if ($i === $lastIndex) {
                $allocated = round($remainingDiscount, 2);
            } else {
                $allocated = $subtotal > 0
                    ? round($row['line_gross'] * $discount / $subtotal, 2)
                    : 0.0;
                $allocated = min($allocated, $row['line_gross'], $remainingDiscount);
            }

            $row['discount_allocated'] = round($allocated, 2);
            $row['net_amount'] = round($row['line_gross'] - $allocated, 2);
            $remainingDiscount = round($remainingDiscount - $allocated, 2);
        }
        unset($row);

        $taxableNet = round(array_sum(array_map(
            fn (array $r): float => $r['taxable'] ? $r['net_amount'] : 0.0,
            $normalized
        )), 2);
        $nonTaxableNet = round(array_sum(array_map(
            fn (array $r): float => $r['taxable'] ? 0.0 : $r['net_amount'],
            $normalized
        )), 2);

        $ppnTotal = round($taxableNet * self::PPN_RATE / (1 + self::PPN_RATE), 2);
        $allocatedPpn = 0.0;
        $taxableIndices = array_values(array_filter(
            array_keys($normalized),
            fn (int $i): bool => $normalized[$i]['taxable']
        ));

        foreach ($taxableIndices as $i) {
            $normalized[$i]['ppn_amount'] = round(
                $normalized[$i]['net_amount'] * self::PPN_RATE / (1 + self::PPN_RATE),
                2
            );
            $allocatedPpn = round($allocatedPpn + $normalized[$i]['ppn_amount'], 2);
        }

        if ($taxableIndices !== []) {
            $lastTaxable = $taxableIndices[count($taxableIndices) - 1];
            $normalized[$lastTaxable]['ppn_amount'] = round(
                $normalized[$lastTaxable]['ppn_amount'] + ($ppnTotal - $allocatedPpn),
                2
            );
        }

        $costTotal = round(array_sum(array_map(
            fn (array $r): float => round($r['cost_price'] * $r['qty'], 2),
            $normalized
        )), 2);

        $missingCost = false;
        foreach ($normalized as $r) {
            if ($r['qty'] > 0 && $r['cost_price'] <= 0) {
                $missingCost = true;
                break;
            }
        }

        $total = round($taxableNet + $nonTaxableNet, 2);

        return [
            'items' => $normalized,
            'subtotal' => round($subtotal, 2),
            'discount_amount' => $discount,
            'taxable_net' => $taxableNet,
            'non_taxable_net' => $nonTaxableNet,
            'ppn' => $ppnTotal,
            'revenue' => round($total - $ppnTotal, 2),
            'cost_total' => $costTotal,
            'missing_cost' => $missingCost,
            'total' => $total,
        ];
    }
}