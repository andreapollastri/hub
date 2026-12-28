<?php

namespace App\Enums;

enum ProjectStack: string
{
    case Laravel = 'laravel';
    case Symfony = 'symfony';
    case WordPress = 'wordpress';
    case Package = 'package';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Laravel => 'Laravel',
            self::Symfony => 'Symfony',
            self::WordPress => 'WordPress',
            self::Package => 'Composer package',
            self::Other => 'Other PHP',
        };
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $stack) => ['value' => $stack->value, 'label' => $stack->label()], self::cases());
    }
}
