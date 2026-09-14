<?php

declare(strict_types=1);

namespace Journal\Contracts;

final readonly class AbsenceDocument
{
    public function __construct(public ?string $number = null, public ?string $date = null, public ?string $comment = null) {}

    public function encode(): string
    {
        if ($this->date !== null && ! self::validDate($this->date)) {
            throw new JournalException('Некорректная дата документа.');
        }
        $value = json_encode(['v' => 1, 'number' => $this->number, 'date' => $this->date, 'comment' => $this->comment], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if (mb_strlen($value) > 200) {
            throw new JournalException('Реквизиты вместе с комментарием не должны превышать 200 символов.');
        }

        return $value;
    }

    public static function validDate(string $date): bool
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);

        return $parsed !== false && $parsed->format('Y-m-d') === $date;
    }
}
