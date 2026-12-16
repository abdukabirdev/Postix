<?php

declare(strict_types=1);

namespace App\Application\Telegram\Payments;

use RuntimeException;

/**
 * An error of Payme's Merchant API: its code, the words in three languages
 * (Payme shows them to the payer), and `data` (for an account error, the
 * account field's name).
 */
final class PaymeError extends RuntimeException
{
    private const WORDS = [
        -32700 => ['Ошибка разбора JSON', 'JSON xato', 'Parse error'],
        -32600 => ['Неверный запрос', "Noto'g'ri so'rov", 'Invalid request'],
        -32601 => ['Метод не найден', 'Metod topilmadi', 'Method not found'],
        -32504 => ['Недостаточно привилегий для выполнения метода', "Metodni bajarish uchun huquq yetarli emas", 'Insufficient privileges'],
        -32400 => ['Системная ошибка', 'Tizim xatosi', 'System error'],
        -31001 => ['Неверная сумма', "Noto'g'ri summa", 'Wrong amount'],
        -31003 => ['Транзакция не найдена', 'Tranzaksiya topilmadi', 'Transaction not found'],
        -31007 => ['Невозможно отменить транзакцию', "Tranzaksiyani bekor qilib bo'lmaydi", 'Unable to cancel the transaction'],
        -31008 => ['Невозможно выполнить операцию', "Amalni bajarib bo'lmaydi", 'Unable to perform the operation'],
        -31050 => ['Заказ не найден', 'Buyurtma topilmadi', 'Order not found'],
        -31051 => ['Заказ уже оплачен или закрыт', "Buyurtma allaqachon to'langan yoki yopilgan", 'The order is already paid or closed'],
        -31052 => ['Доступ к боту закрыт администратором', 'Botga kirish administrator tomonidan yopilgan', 'Access to the bot is closed by the admin'],
        -31053 => ['Заказ уже ожидает оплаты', "Buyurtma allaqachon to'lovni kutmoqda", 'The order is already awaiting payment'],
    ];

    public function __construct(int $code, public readonly ?string $data = null)
    {
        parent::__construct(self::WORDS[$code][2] ?? 'Error', $code);
    }

    /** @return array{code: int, message: array{ru: string, uz: string, en: string}, data: string|null} */
    public function toArray(): array
    {
        $words = self::WORDS[$this->getCode()] ?? ['Ошибка', 'Xato', 'Error'];

        return [
            'code' => $this->getCode(),
            'message' => ['ru' => $words[0], 'uz' => $words[1], 'en' => $words[2]],
            'data' => $this->data,
        ];
    }
}
