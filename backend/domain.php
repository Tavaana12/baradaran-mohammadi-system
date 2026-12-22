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

function backupTableNames(): array {
    return ['users','customers','products','sales','sale_items','supplier_ledger','purchases','purchase_items','cash_transactions','customer_ledger','stock_movements'];
}
function validateBackupDocument(mixed $document): array {
    if (!is_array($document) || ($document['format'] ?? null) !== 'baradaran-mohammadi-backup' || ($document['version'] ?? null) !== 1 || !isset($document['tables']) || !is_array($document['tables'])) {
        throw new InvalidArgumentException('ساختار فایل پشتیبان معتبر نیست یا نسخه آن پشتیبانی نمی‌شود.');
    }
    $expected = backupTableNames();
    if (array_diff($expected, array_keys($document['tables'])) || array_diff(array_keys($document['tables']), $expected)) {
        throw new InvalidArgumentException('فایل پشتیبان با ساختار این سیستم مطابقت ندارد.');
    }
    foreach ($expected as $table) {
        if (!is_array($document['tables'][$table]) || !array_is_list($document['tables'][$table])) {
            throw new InvalidArgumentException('ساختار اطلاعات جدول '.$table.' معتبر نیست.');
        }
        foreach ($document['tables'][$table] as $row) {
            if (!is_array($row) || array_is_list($row)) {
                throw new InvalidArgumentException('یکی از ردیف‌های فایل پشتیبان معتبر نیست.');
            }
        }
    }
    return $document['tables'];
}
