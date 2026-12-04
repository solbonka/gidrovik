<?php

namespace App\Enums;

enum StockMovementType: string
{
    case RECEIPT = 'receipt';
    case TRANSFER = 'transfer';
    case WRITE_OFF = 'write_off';
    case RETURN = 'return';
    case INVENTORY = 'inventory';
    case SALE = 'sale';
    case PICK = 'pick';

    public function label(): string
    {
        return match ($this) {
            self::RECEIPT => 'Поступление',
            self::TRANSFER => 'Перемещение',
            self::WRITE_OFF => 'Списание',
            self::RETURN => 'Возврат',
            self::INVENTORY => 'Корректировка инвентаризации',
            self::SALE => 'Продажа',
            self::PICK => 'Комплектация',
        };
    }
}
