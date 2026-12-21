<?php
declare(strict_types=1);
function money(mixed $value): float {
    if (!is_numeric($value) || !is_finite((float)$value) || (float)$value < 0) {
        throw new InvalidArgumentException('مبلغ یا مقدار نامعتبر است.');
    }
    return round((float)$value, 2);
}
function quantityValue(mixed $value): float {
    if (!is_numeric($value) || !is_finite((float)$value) || (float)$value < 0) {
        throw new InvalidArgumentException('تعداد یا مقدار نامعتبر است.');
    }
    return round((float)$value, 3);
}
function calculateSaleTotals(array $items): array {
    if ($items === []) throw new InvalidArgumentException('حداقل یک قلم جنس لازم است.');
    $subtotal=0.0; $cost=0.0;
    foreach ($items as $item) {
        $qty=quantityValue($item['quantity'] ?? null);
        if ($qty <= 0) throw new InvalidArgumentException('تعداد باید بیشتر از صفر باشد.');
        $price=money($item['unit_price'] ?? null);
        $unitCost=money($item['unit_cost'] ?? null);
        $subtotal += $qty*$price;
        $cost += $qty*$unitCost;
    }
    return ['subtotal'=>round($subtotal,2),'cost'=>round($cost,2),'profit'=>round($subtotal-$cost,2)];
}
