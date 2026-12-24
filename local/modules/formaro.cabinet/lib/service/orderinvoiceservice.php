<?php

namespace Formaro\Cabinet\Service;

use Formaro\Cabinet\Settings\MarketplaceRequisites;

/**
 * «Счёт на оплату» заказа в PDF («Скачать счёт» в «Ваших заказах»,
 * /local/ajax/order_invoice.php) — по обычной форме: банковские реквизиты
 * получателя, поставщик и покупатель, товары, итог с промокодом, сумма
 * прописью, подписи.
 *
 * Счёт всегда выставляет юрлицо самого маркетплейса, а не продавец:
 * получатель платежа и поставщик — маркетплейс. Реквизиты — из настроек
 * модуля (MarketplaceRequisites: Настройки модулей → «Реквизиты
 * площадки»); незаполненные поля остаются пустыми. НДС не указывается.
 *
 * Дата счёта — когда площадка его выставила (invoice_date; у ещё не
 * выставленного — сегодня, предпросмотр для администратора). Под суммой —
 * оговорки ТЗ «Финансы»: срок действия (OrderInvoiceFlowService::
 * INVOICE_DAYS рабочих дня) и что доставку заказчик оплачивает
 * транспортной компании.
 *
 * PDF — встроенной библиотекой tFPDF (vendor/tfpdf/tfpdf.php) со шрифтом
 * PT Sans из /bitrix/fonts/ (кириллица), без зависимости от модуля sale.
 */
class OrderInvoiceService
{
    private const MARGIN = 15;
    private const WIDTH = 180; // A4 минус поля

    /** @var \tFPDF */
    private $pdf;

    /** @return string содержимое PDF */
    public static function pdf(array $order): string
    {
        if (!defined('FPDF_FONTPATH')) {
            define('FPDF_FONTPATH', $_SERVER['DOCUMENT_ROOT'] . '/bitrix/fonts/');
        }
        require_once dirname(__DIR__, 2) . '/vendor/tfpdf/tfpdf.php';

        return (new self())->render($order);
    }

    private function render(array $order): string
    {
        $legal = MarketplaceRequisites::get();
        $sellerName = $legal['name_full'] ?: $legal['name_short'];

        $this->pdf = new \tFPDF('P', 'mm', 'A4');
        $pdf = $this->pdf;
        $pdf->AddFont('Font', '', 'pt_sans-regular.ttf', true);
        $pdf->AddFont('Font', 'B', 'pt_sans-bold.ttf', true);
        $pdf->SetMargins(self::MARGIN, self::MARGIN, self::MARGIN);
        $pdf->SetAutoPageBreak(true, self::MARGIN);
        $pdf->SetTitle('Счёт на оплату ' . $order['order_number'], true);
        $pdf->AddPage();

        $this->bankTable($sellerName, $legal);

        $date = strtotime((string)($order['invoice_date'] ?? '')) ?: time();
        $due = strtotime((string)($order['invoice_due'] ?? '')) ?: OrderInvoiceFlowService::dueDate($date)->getTimestamp();
        $pdf->Ln(8);
        $pdf->SetFont('Font', 'B', 15);
        $pdf->MultiCell(self::WIDTH, 7, 'Счёт на оплату № ' . $order['order_number'] . ' от ' . FormatDate('j F Y', $date) . ' г.');
        $pdf->Ln(1);
        $pdf->SetLineWidth(0.6);
        $pdf->Line(self::MARGIN, $pdf->GetY(), self::MARGIN + self::WIDTH, $pdf->GetY());
        $pdf->SetLineWidth(0.2);
        $pdf->Ln(4);

        $seller = [$sellerName];
        $seller[] = $legal['inn'] !== '' ? 'ИНН ' . $legal['inn'] : '';
        $seller[] = $legal['kpp'] !== '' ? 'КПП ' . $legal['kpp'] : '';
        $seller[] = $legal['ogrn'] !== '' ? MarketplaceRequisites::ogrnLabel($legal['ogrn']) . ' ' . $legal['ogrn'] : '';
        $seller[] = $legal['legal_address'] ?: $legal['actual_address'];
        $seller[] = $legal['phone'] !== '' ? 'тел. ' . $legal['phone'] : '';
        $this->party('Поставщик:', $seller);

        $customer = $order['customer'] ?? [];
        $this->party('Покупатель:', [
            $customer['name'] ?? '',
            $customer['phone'] ?? '' ? 'тел. ' . $customer['phone'] : '',
            $customer['email'] ?? '',
            $customer['address'] ?? '',
        ]);
        $pdf->Ln(3);

        $this->itemsTable($order['items']);
        $this->totals($order);

        $count = count($order['items']);
        $pdf->Ln(4);
        $pdf->SetFont('Font', '', 10);
        $pdf->MultiCell(self::WIDTH, 5, 'Всего наименований ' . $count . ', на сумму ' . $this->money($order['total']) . ' руб.');
        $pdf->SetFont('Font', 'B', 10);
        $pdf->MultiCell(self::WIDTH, 5, $this->sumInWords((float)$order['total']));
        $pdf->Ln(2);
        $pdf->SetFont('Font', '', 9);
        $pdf->MultiCell(self::WIDTH, 4.5, 'Счёт действителен в течение ' . OrderInvoiceFlowService::INVOICE_DAYS . '-х рабочих дней — до ' . date('d.m.Y', $due) . ' г. В случае неоплаты счёт аннулируется.');
        $pdf->MultiCell(self::WIDTH, 4.5, 'Стоимость доставки в счёт не входит: её оплачивает заказчик транспортной компании при получении товара.');
        $pdf->Ln(2);
        $pdf->SetLineWidth(0.6);
        $pdf->Line(self::MARGIN, $pdf->GetY(), self::MARGIN + self::WIDTH, $pdf->GetY());
        $pdf->SetLineWidth(0.2);
        $pdf->Ln(10);

        $this->signature('Руководитель', $legal['ceo_name']);
        $pdf->Ln(8);
        $this->signature('Бухгалтер', $legal['accountant_name']);

        return $pdf->Output('', 'S');
    }

    /** Банковские реквизиты получателя — таблица в шапке счёта. */
    private function bankTable(string $sellerName, array $legal): void
    {
        $pdf = $this->pdf;
        $x = self::MARGIN;
        $y = $pdf->GetY();
        $left = 105;
        $label = 20;
        $right = self::WIDTH - $left - $label;
        $h = 6;

        $pdf->SetFont('Font', '', 10);
        // Банк получателя (2 строки) | БИК / Сч. №
        $pdf->Rect($x, $y, $left, $h * 2);
        $pdf->SetXY($x + 1, $y + 1);
        $pdf->MultiCell($left - 2, 4.5, $this->fit((string)($legal['bank_name'] ?? ''), $left - 2, 1));
        $pdf->SetXY($x + 1, $y + $h * 2 - 4.5);
        $pdf->SetFont('Font', '', 8);
        $pdf->Cell($left - 2, 4, 'Банк получателя');
        $pdf->SetFont('Font', '', 10);
        $pdf->SetXY($x + $left, $y);
        $pdf->Cell($label, $h, 'БИК', 1);
        $pdf->Cell($right, $h, (string)($legal['bik'] ?? ''), 'LTR');
        $pdf->SetXY($x + $left, $y + $h);
        $pdf->Cell($label, $h, 'Сч. №', 1);
        $pdf->Cell($right, $h, (string)($legal['corr_account'] ?? ''), 'LRB');

        // ИНН | КПП || Сч. № ; Получатель
        $y += $h * 2;
        $half = $left / 2;
        $pdf->SetXY($x, $y);
        $pdf->Cell($half, $h, 'ИНН ' . ($legal['inn'] ?? ''), 1);
        $pdf->Cell($half, $h, 'КПП ' . ($legal['kpp'] ?? ''), 1);
        $pdf->Cell($label, $h * 3, '', 1);
        $pdf->Cell($right, $h * 3, '', 1);
        $pdf->SetXY($x + $left, $y);
        $pdf->Cell($label, $h, 'Сч. №');
        $pdf->Cell($right, $h, (string)($legal['account'] ?? ''));
        $pdf->Rect($x, $y + $h, $left, $h * 2);
        $pdf->SetXY($x + 1, $y + $h + 1);
        $pdf->MultiCell($left - 2, 4.5, $this->fit($sellerName, $left - 2, 1));
        $pdf->SetXY($x + 1, $y + $h * 3 - 4.5);
        $pdf->SetFont('Font', '', 8);
        $pdf->Cell($left - 2, 4, 'Получатель');
        $pdf->SetFont('Font', '', 10);
        $pdf->SetXY($x, $y + $h * 3);
    }

    /** «Поставщик:» / «Покупатель:» — подпись слева, данные через запятую. */
    private function party(string $title, array $lines): void
    {
        $pdf = $this->pdf;
        $pdf->SetFont('Font', '', 10);
        $pdf->Cell(28, 5, $title);
        $pdf->SetFont('Font', 'B', 10);
        $pdf->MultiCell(self::WIDTH - 28, 5, implode(', ', array_filter(array_map('trim', $lines), 'strlen')));
        $pdf->Ln(2);
    }

    private function itemsTable(array $items): void
    {
        $pdf = $this->pdf;
        $cols = [['№', 9, 'C'], ['Товары (работы, услуги)', 94, 'L'], ['Кол-во', 17, 'R'], ['Ед.', 12, 'C'], ['Цена', 24, 'R'], ['Сумма', 24, 'R']];

        $pdf->SetFont('Font', 'B', 10);
        foreach ($cols as [$title, $w]) {
            $pdf->Cell($w, 7, $title, 1, 0, 'C');
        }
        $pdf->Ln();

        $pdf->SetFont('Font', '', 9);
        foreach (array_values($items) as $i => $item) {
            $name = (string)($item['name'] ?? '');
            $details = array_filter([$item['sku'] ?? '' ? 'арт. ' . $item['sku'] : '', $item['color'] ?? '', $item['size'] ?? '']);
            if ($details) {
                $name .= ' (' . implode(', ', $details) . ')';
            }
            $lines = $this->wrap($name, $cols[1][1] - 3); // минус внутренние поля Cell
            $h = max(1, count($lines)) * 4.5 + 1.5;
            if ($pdf->GetY() + $h > $pdf->h - self::MARGIN) {
                $pdf->AddPage();
            }
            $qty = (int)($item['qty'] ?? 0);
            $price = (float)($item['price'] ?? 0);
            $values = [(string)($i + 1), '', (string)$qty, 'шт', $this->money($price), $this->money($price * $qty)];

            $x = $pdf->GetX();
            $y = $pdf->GetY();
            foreach ($cols as $c => [, $w, $align]) {
                $pdf->Rect($x, $y, $w, $h);
                if ($c === 1) {
                    // Строки — уже разбитые wrap(), без переноса MultiCell
                    // (он считает ширину иначе, и высота строки не сходится).
                    foreach ($lines as $n => $line) {
                        $pdf->SetXY($x, $y + 0.75 + $n * 4.5);
                        $pdf->Cell($w, 4.5, $line);
                    }
                } else {
                    $pdf->SetXY($x, $y);
                    $pdf->Cell($w, $h, $values[$c], 0, 0, $align);
                }
                $x += $w;
            }
            $pdf->SetXY(self::MARGIN, $y + $h);
        }
    }

    private function totals(array $order): void
    {
        $pdf = $this->pdf;
        $rows = [['Итого:', $order['subtotal']]];
        if ((float)$order['discount_amount'] > 0) {
            $rows[] = ['Скидка' . ($order['coupon_code'] ? ' (промокод ' . $order['coupon_code'] . ')' : '') . ':', -$order['discount_amount']];
        }
        $rows[] = ['Всего к оплате:', $order['total']];

        $pdf->Ln(1);
        foreach ($rows as [$label, $sum]) {
            $pdf->SetFont('Font', 'B', 10);
            $pdf->Cell(self::WIDTH - 24, 6, $label, 0, 0, 'R');
            $pdf->Cell(24, 6, $this->money($sum), 0, 1, 'R');
        }
    }

    private function signature(string $role, string $name): void
    {
        $pdf = $this->pdf;
        $pdf->SetFont('Font', 'B', 10);
        $pdf->Cell(30, 6, $role);
        $x = $pdf->GetX();
        $pdf->Line($x, $pdf->GetY() + 5, $x + 60, $pdf->GetY() + 5);
        $pdf->SetX($x + 64);
        $pdf->SetFont('Font', '', 10);
        $pdf->Cell(80, 6, $name);
        $pdf->Ln();
    }

    private function money($value): string
    {
        return number_format((float)$value, 2, ',', ' ');
    }

    /** Текст по словам в строки шириной $width мм. */
    private function wrap(string $text, float $width): array
    {
        $lines = [];
        $line = '';
        foreach (preg_split('/\s+/u', trim($text)) as $word) {
            $try = $line === '' ? $word : $line . ' ' . $word;
            if ($line !== '' && $this->pdf->GetStringWidth($try) > $width) {
                $lines[] = $line;
                $line = $word;
            } else {
                $line = $try;
            }
        }
        if ($line !== '') {
            $lines[] = $line;
        }

        return $lines;
    }

    /** Не больше $maxLines строк — длинное название банка/продавца не ломает таблицу. */
    private function fit(string $text, float $width, int $maxLines): string
    {
        return implode("\n", array_slice($this->wrap($text, $width), 0, $maxLines + 1));
    }

    /** Сумма прописью в рублях и копейках на русском (замена Number2Word_Rus из sale). */
    private function sumInWords(float $amount): string
    {
        $totalKopecks = (int)round(abs($amount) * 100);
        $rub = intdiv($totalKopecks, 100);
        $kop = $totalKopecks % 100;

        $hundreds = ['', 'сто', 'двести', 'триста', 'четыреста', 'пятьсот', 'шестьсот', 'семьсот', 'восемьсот', 'девятьсот'];
        $tens = ['', '', 'двадцать', 'тридцать', 'сорок', 'пятьдесят', 'шестьдесят', 'семьдесят', 'восемьдесят', 'девяносто'];
        $teens = ['десять', 'одиннадцать', 'двенадцать', 'тринадцать', 'четырнадцать', 'пятнадцать', 'шестнадцать', 'семнадцать', 'восемнадцать', 'девятнадцать'];
        $onesMale = ['', 'один', 'два', 'три', 'четыре', 'пять', 'шесть', 'семь', 'восемь', 'девять'];
        $onesFemale = ['', 'одна', 'две', 'три', 'четыре', 'пять', 'шесть', 'семь', 'восемь', 'девять'];
        $groups = [
            0 => [false, '', '', ''],
            1 => [true, 'тысяча', 'тысячи', 'тысяч'],
            2 => [false, 'миллион', 'миллиона', 'миллионов'],
            3 => [false, 'миллиард', 'миллиарда', 'миллиардов'],
        ];

        $parts = [];
        if ($rub === 0) {
            $parts[] = 'ноль';
        } else {
            $triplets = [];
            $n = $rub;
            while ($n > 0) {
                $triplets[] = $n % 1000;
                $n = intdiv($n, 1000);
            }
            for ($g = count($triplets) - 1; $g >= 0; $g--) {
                $v = $triplets[$g];
                if ($v === 0) {
                    continue;
                }
                [$isFemale, $f1, $f2, $f5] = $groups[$g] ?? [false, '', '', ''];
                $h = intdiv($v, 100);
                $d = intdiv($v % 100, 10);
                $u = $v % 10;
                if ($h > 0) {
                    $parts[] = $hundreds[$h];
                }
                if ($d === 1) {
                    $parts[] = $teens[$u];
                } else {
                    if ($d > 1) {
                        $parts[] = $tens[$d];
                    }
                    if ($u > 0) {
                        $parts[] = $isFemale ? $onesFemale[$u] : $onesMale[$u];
                    }
                }
                if ($f1 !== '') {
                    $parts[] = $this->morph($v, $f1, $f2, $f5);
                }
            }
        }

        $parts[] = $this->morph($rub, 'рубль', 'рубля', 'рублей');
        $parts[] = sprintf('%02d %s', $kop, $this->morph($kop, 'копейка', 'копейки', 'копеек'));

        $text = implode(' ', $parts);

        return mb_strtoupper(mb_substr($text, 0, 1, 'UTF-8'), 'UTF-8') . mb_substr($text, 1, null, 'UTF-8');
    }

    private function morph(int $n, string $f1, string $f2, string $f5): string
    {
        $n = abs($n) % 100;
        if ($n >= 11 && $n <= 19) {
            return $f5;
        }
        $n %= 10;
        if ($n === 1) {
            return $f1;
        }
        if ($n >= 2 && $n <= 4) {
            return $f2;
        }

        return $f5;
    }
}
