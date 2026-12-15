<?php

namespace Boshnik\PbAuth\Support;

/**
 * Разбор CBOR (RFC 8949) в том объёме, который нужен WebAuthn: объект
 * аттестации (`attestationObject`) и открытый ключ COSE внутри данных
 * аутентификатора.
 *
 * Понимает целые без знака и отрицательные, байтовые и текстовые строки,
 * массивы, словари, теги (значение под тегом отдаётся как есть, сам тег
 * отбрасывается) и простые значения false, true, null. Числа с плавающей
 * точкой, строки неопределённой длины и `undefined` не встречаются ни в
 * CTAP2, ни в COSE и отклоняются.
 *
 * Вход приходит от клиента, поэтому каждое чтение сверяется с длиной: длина
 * строки или число элементов, которые не поместятся в оставшиеся байты,
 * отклоняются до выделения памяти, вложенность ограничена MAX_DEPTH. Мусор,
 * обрезанный вход и повтор ключа в словаре — WebAuthnException, а не
 * зависание и не чтение за границей.
 *
 * Байтовая и текстовая строки обе отдаются строкой PHP; текстовая обязана
 * быть корректным UTF-8. Различать их WebAuthn не нужно: где ждут байты
 * (координаты ключа, идентификатор), вызывающий сверяет длину.
 */
class Cbor
{
    public const MAX_DEPTH = 16;

    private string $data;
    private int $offset;
    private int $length;

    private function __construct(string $data, int $offset)
    {
        $this->data = $data;
        $this->offset = $offset;
        $this->length = strlen($data);
    }

    /**
     * Ровно одно значение на весь вход: лишние байты после него — ошибка.
     */
    public static function decode(string $data)
    {
        $offset = 0;
        $value = static::decodeAt($data, $offset);

        if ($offset !== strlen($data)) {
            throw new WebAuthnException(WebAuthnException::MALFORMED, 'CBOR: лишние байты после значения');
        }

        return $value;
    }

    /**
     * Одно значение с позиции `$offset`; после разбора `$offset` указывает на
     * первый байт за ним. Нужен данным аутентификатора: ключ COSE лежит там
     * без длины, и где он кончается, известно только после разбора.
     */
    public static function decodeAt(string $data, int &$offset)
    {
        if ($offset < 0 || $offset >= strlen($data)) {
            throw new WebAuthnException(WebAuthnException::MALFORMED, 'CBOR: пустой вход');
        }

        $reader = new static($data, $offset);
        $value = $reader->item(0);
        $offset = $reader->offset;

        return $value;
    }

    private function item(int $depth)
    {
        if ($depth > static::MAX_DEPTH) {
            throw new WebAuthnException(WebAuthnException::MALFORMED, 'CBOR: слишком глубокая вложенность');
        }

        $initial = ord($this->take(1));
        $major = $initial >> 5;
        $info = $initial & 0x1f;

        if ($major === 7) {
            return $this->simple($info);
        }

        $argument = $this->argument($info);

        switch ($major) {
            case 0:
                return $argument;
            case 1:
                return -1 - $argument;
            case 2:
                return $this->take($argument);
            case 3:
                $text = $this->take($argument);
                if (!mb_check_encoding($text, 'UTF-8')) {
                    throw new WebAuthnException(WebAuthnException::MALFORMED, 'CBOR: текстовая строка не UTF-8');
                }

                return $text;
            case 4:
                $this->fits($argument);
                $items = [];
                for ($i = 0; $i < $argument; $i++) {
                    $items[] = $this->item($depth + 1);
                }

                return $items;
            case 5:
                $this->fits($argument, 2);
                $map = [];
                for ($i = 0; $i < $argument; $i++) {
                    $key = $this->item($depth + 1);
                    if (!is_int($key) && !is_string($key)) {
                        throw new WebAuthnException(WebAuthnException::MALFORMED, 'CBOR: ключ словаря не число и не строка');
                    }
                    if (array_key_exists($key, $map)) {
                        throw new WebAuthnException(WebAuthnException::MALFORMED, 'CBOR: ключ словаря повторяется');
                    }
                    $map[$key] = $this->item($depth + 1);
                }

                return $map;
            default:
                // Тег: значение под ним, сам номер тега WebAuthn не нужен.
                return $this->item($depth + 1);
        }
    }

    /**
     * Аргумент заголовка: число в младших пяти битах или в 1, 2, 4, 8 байтах
     * следом. 31 — неопределённая длина, 28–30 зарезервированы.
     */
    private function argument(int $info): int
    {
        if ($info < 24) {
            return $info;
        }

        switch ($info) {
            case 24:
                return ord($this->take(1));
            case 25:
                return unpack('n', $this->take(2))[1];
            case 26:
                return unpack('N', $this->take(4))[1];
            case 27:
                $value = unpack('J', $this->take(8))[1];
                if ($value < 0) {
                    // Больше PHP_INT_MAX: ни длина, ни число WebAuthn таким не бывают.
                    throw new WebAuthnException(WebAuthnException::MALFORMED, 'CBOR: число вне диапазона');
                }

                return $value;
            default:
                throw new WebAuthnException(WebAuthnException::MALFORMED, 'CBOR: неопределённая длина или зарезервированный заголовок');
        }
    }

    private function simple(int $info)
    {
        switch ($info) {
            case 20:
                return false;
            case 21:
                return true;
            case 22:
                return null;
            default:
                throw new WebAuthnException(WebAuthnException::MALFORMED, 'CBOR: неподдерживаемое простое значение');
        }
    }

    /**
     * Каждый элемент занимает хотя бы байт (пара словаря — два): число
     * элементов больше остатка входа — заведомо обрезанный или поддельный
     * вход, и памяти под него не выделяем.
     */
    private function fits(int $items, int $bytesPerItem = 1): void
    {
        // Делением, а не умножением: число пар словаря на 2 переполнилось бы
        // во float.
        if ($items < 0 || $items > intdiv($this->length - $this->offset, $bytesPerItem)) {
            throw new WebAuthnException(WebAuthnException::MALFORMED, 'CBOR: элементов больше, чем байтов');
        }
    }

    private function take(int $count): string
    {
        if ($count < 0 || $count > $this->length - $this->offset) {
            throw new WebAuthnException(WebAuthnException::MALFORMED, 'CBOR: вход обрезан');
        }

        $bytes = (string)substr($this->data, $this->offset, $count);
        $this->offset += $count;

        return $bytes;
    }
}
