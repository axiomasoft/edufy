<?php

declare(strict_types=1);

namespace AiCore\Contracts;

/**
 * Медиапоток, транскрипт и image_hash сессии не являются носителем биометрической
 * идентификации, пока не переданы в контур распознавания личности.
 *
 * Собственный контур идентификации или аутентификации в периметре плана не строится:
 * ст. 15 572-ФЗ закрывает его независимо от согласия. Пересечение границы — обработка
 * без аккредитации (1–2 млн ₽), без согласия (300–700 тыс. ₽) и утечка биометрии
 * (15–20 млн ₽). Согласие не легализует запрещённый контур.
 */
interface InteractiveBiometricBoundary
{
    /** @return list<string> Ключи, запрещённые в payload внешнего вызова. */
    public static function forbiddenPayloadKeys(): array;

    /** @return list<string> Файлы и каталоги, которые собирают payload внешнего вызова. */
    public static function outboundPayloadPaths(): array;
}
