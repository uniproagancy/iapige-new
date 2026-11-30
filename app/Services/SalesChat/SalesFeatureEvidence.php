<?php

namespace App\Services\SalesChat;

use Illuminate\Database\Eloquent\Builder;

/** Recognize explicit public evidence when suppliers omit normalized facets. */
final class SalesFeatureEvidence
{
    private function __construct(
        private readonly array $attributes,
        private readonly array $tokens,
        private readonly array $labels,
        private readonly array $bare = [],
        private readonly array $negative = [],
        private readonly bool $labelledOnly = false,
        private readonly array $bareUnits = [],
    ) {}

    public static function from(string $attribute, string $value): ?self
    {
        $key = self::key($attribute);
        $v = self::key($value);
        $screen = ['screen size', 'screen diagonal', 'display size', 'diagonal', 'spec-screen-diagonal', 'main-screen-inch',
            'ekranis-zoma', 'ekranis-diagonali', 'ekrani-ekranis-diagonali', 'screen', 'ეკრანის ზომა', 'ეკრანის დიაგონალი', 'zoma'];
        if (self::is($key, $screen) && preg_match('/^\s*(\d{1,3})\s*(?:["“”″]|inches?|in|დიუმ\pL*|დუიმ\pL*)?(?:\s*\(\d+\s*(?:cm|სმ)\))?\s*$/iuD', str_replace('-', ' ', $value), $number)) {
            $n = (int) $number[1];
            if ($n < 10 || $n > 150) {
                return null;
            }
            $tokens = [$n.' inch', $n.' inches', $n.'in', $n.'"', $n.'″', $n.'”', $n.' დიუმი', $n.' დუიმი',
                $n.' დიუმიანი', $n.' დუიმიანი', $n.'დიუმიანი', $n.'დუიმიანი'];
            foreach (array_unique([(int) floor($n * 2.54), (int) ceil($n * 2.54)]) as $cm) {
                foreach (['cm', ' cm', 'სმ', ' სმ'] as $unit) {
                    // A title such as Marazzi 55 (140cm) is explicit; arbitrary model 55 is not.
                    $tokens[] = $n.' '.$cm.$unit;
                }
            }
            return new self($screen, $tokens, ['screen size', 'screen diagonal', 'ეკრანის ზომა', 'ეკრანის დიაგონალი'], [(string) $n], [], false,
                ['inch', 'inches', 'in', '"', '″', '”', 'ინჩი', 'დუიმი', 'დიუმი']);
        }

        $resolution = ['resolution', 'screen resolution', 'display resolution', 'native resolution', 'garchevadoba',
            'ekranis-garchevadoba', 'rezolutsia', 'გარჩევადობა', 'ეკრანის გარჩევადობა', 'რეზოლუცია'];
        if (self::is($key, $resolution) && (in_array($v, ['4k','uhd','4kuhd','uhd4k','ultrahd','ultrahd4k'], true)
            || preg_match('/^3840(?:x|×)?2160(?:4kuhd|uhd4k|4k|uhd)?$/D', $v))) {
            return new self($resolution, ['4k','uhd','ultra hd','3840x2160','3840×2160','3840 x 2160','3840 × 2160','3840 2160'],
                ['resolution', 'screen resolution', 'native resolution', 'გარჩევადობა', 'ეკრანის გარჩევადობა'], [],
                ['4k upscaling','4k compatible','supports 4k','4k input']);
        }

        $smart = ['smart tv', 'smart', 'smart-tv', 'სმარტი', 'სმარტ ტელევიზორი', 'სმარტ ტვ', 'სმარტ ფუნქცია', 'type', 'ტიპი', 'tipi', 'tv type'];
        if (self::is($key, $smart) && (in_array($v, ['smarttv', 'smart','სმარტი','სმარტტვ','სმარტტელევიზორი'], true)
            || (self::is($key, array_slice($smart, 0, 7)) && in_array($v, ['yes','true','კი','დიახ','აქვს'], true)))) {
            return new self(array_slice($smart, 0, 7), ['smart tv','smart','android tv','google tv','webos','tizen','სმარტ','სმარტი'],
                ['smart tv','smart','სმარტ ფუნქცია'], [],
                ['non smart','not smart','no smart','არ არის smart','არ არის სმარტ','არ აქვს smart','არ აქვს სმარტ']);
        }

        $frost = ['no frost','frost','cooling system','cooling type','defrost type','defrosting','freezing type','gayinvis-tipi',
            'gagrilebis-tipi','gaghrilebis-tipi','gayinvis-sistema','mushaobis-printipi','მუშაობის პრინციპი','ყინვის ტიპი',
            'გაყინვის ტიპი','გაგრილების ტიპი','გაგრილების სისტემა','type','ტიპი','tipi'];
        if (self::is($key, $frost) && in_array($v, ['nofrost','totalnofrost','fullnofrost','dryfrost','მშრალიყინვა','მშრალიყინვით',
            'მშრალიგაყინვა','მშრალიგაგრილება','mshraliqinva','mshraligayinva','mshraligagrileba'], true)) {
            return new self(array_slice($frost, 0, -3), ['no frost','nofrost','total no frost','full no frost','dry frost','მშრალი ყინვა',
                'მშრალი ყინვით','მშრალი გაყინვა','მშრალი გაგრილება','mshrali qinva'],
                ['cooling type','defrost type','freezing type','cooling system','ყინვის ტიპი','გაყინვის ტიპი','გაგრილების სისტემა','მუშაობის პრინციპი'],
                [], ['without no frost','not no frost','არ აქვს no frost']);
        }

        $capacity = ['capacity','volume','total capacity','total volume','net capacity','net volume','motsuloba','saerto-motsuloba',
            'mtliani-motsuloba','mtliani-tevadoba','მოცულობა','ტევადობა','საერთო მოცულობა','საერთო ტევადობა','მთლიანი მოცულობა'];
        if (self::is($key, $capacity) && preg_match('/^\s*(\d{1,4})\s*(?:l|liters?|litres?|ლ|ლიტრ\pL*)?\s*$/iuD', str_replace('-', ' ', $value), $number)) {
            $n = (int) $number[1];
            if ($n < 1 || $n > 5000) {
                return null;
            }
            return new self($capacity, [$n.' l',$n.'l',$n.' liters',$n.' litres',$n.' ლ',$n.'ლ',$n.' ლიტრი',$n.' ლიტრიანი',$n.'ლიტრიანი'],
                ['total capacity','total volume','net capacity','net volume','საერთო მოცულობა','საერთო ტევადობა','მთლიანი მოცულობა','მოცულობა','ტევადობა'], [(string) $n],
                ['freezer capacity '.$n.' l','freezer volume '.$n.' l','freezer '.$n.'l','freezer '.$n.' l',$n.'l freezer',$n.' l freezer',
                    'საყინულის მოცულობა '.$n.' ლ','საყინულის ტევადობა '.$n.' ლ','საყინულე '.$n.' ლ'], false,
                    ['l', 'liter', 'liters', 'litre', 'litres', 'ლ', 'ლიტრი', 'ლიტრები']);
        }
        return null;
    }

    /** The catalog is not limited to a fixed list of technical properties.
     * Only a literal public field label immediately followed by the requested
     * value is proof here, never an unlabelled number or marketing phrase. */
    public static function labelled(string $attribute, string $value, array $aliases = []): ?self
    {
        if (preg_match('/^(?:main-|main-choice-|quality-band-)/i', $value)
            || ! preg_match('/[\pL]/u', $value) || ! preg_match('/[\pL]/u', $attribute)) {
            return null;
        }
        $labels = array_values(array_unique(array_filter([$attribute, ...$aliases], fn ($label) => is_string($label)
            && mb_strlen(trim($label)) >= 3 && mb_strlen($label) <= 100 && ! preg_match('/^(?:main-|main-choice-|quality-band-)/i', $label))));
        if ($labels === [] || mb_strlen($value) > 100 || ! preg_match('/^[\pL\pN\pZ\s._,°\-\/]+$/uD', $value)) {
            return null;
        }
        // Generic text fallback cannot determine whether a measured value is
        // an exact field or the first half of a combined/ranged quantity.
        // Quantities are handled by the real storefront formatter instead.
        if (preg_match('/^\s*\d/u', $value)) {
            return null;
        }
        $negative = ['no '.$value, 'not '.$value, 'without '.$value, 'არ აქვს '.$value, 'არ არის '.$value];
        return new self($labels, [$value], $labels, [], $negative, true);
    }

    public function apply(Builder $query): void
    {
        $keys = array_values(array_unique(array_map(self::key(...), $this->attributes)));
        $isAttribute = fn (Builder $q) => $q->where(fn (Builder $match) => $match
            ->whereRaw(self::compact('attributes.code').' IN ('.implode(',', array_fill(0, count($keys), '?')).')', $keys)
            ->orWhereHas('translations', fn (Builder $labels) => $labels->whereRaw(self::compact('name').' IN ('.implode(',', array_fill(0, count($keys), '?')).')', $keys)));
        $query->where(function (Builder $matches) use ($isAttribute) {
            $matches->whereHas('attributeValues', fn (Builder $values) => $values->whereHas('attribute', $isAttribute)
                ->where(function (Builder $evidence): void {
                    if ($this->bareUnits === []) {
                        $evidence->where(fn (Builder $codes) => $this->evidence($codes, 'attribute_values.code', false))
                            ->orWhereHas('translations', fn (Builder $labels) => $this->evidence($labels, 'label', false));
                    } else {
                        // A numeric internal choice code such as "4" is not
                        // a litre claim. Read the public label, or a bare
                        // reading only when its attribute explicitly declares
                        // the required unit.
                        $evidence->whereHas('translations', fn (Builder $labels) => $this->evidence($labels, 'label', false))
                            ->orWhere(fn (Builder $bare) => $bare->whereHas('attribute', fn (Builder $field) => $this->declaredBareUnit($field))
                                ->whereHas('translations', fn (Builder $labels) => $this->bareOnly($labels, 'label')));
                    }
                }))
                ->orWhereHas('specs', fn (Builder $specs) => $specs->whereHas('attribute', $isAttribute)
                    ->where(function (Builder $evidence): void {
                        $evidence->whereHas('translations', fn (Builder $values) => $this->evidence($values, 'value', false));
                        if ($this->bareUnits !== []) {
                            $evidence->orWhere(fn (Builder $bare) => $bare->whereHas('attribute', fn (Builder $field) => $this->declaredBareUnit($field))
                                ->whereHas('translations', fn (Builder $values) => $this->bareOnly($values, 'value')));
                        }
                    }))
                ->orWhere(function (Builder $unmapped) use ($isAttribute) {
                    // A different structured answer prevails over a title.
                    $unmapped->whereDoesntHave('attributeValues', fn (Builder $values) => $values->whereHas('attribute', $isAttribute))
                        ->whereDoesntHave('specs', fn (Builder $specs) => $specs->whereHas('attribute', $isAttribute))
                        ->whereHas('translations', fn (Builder $text) => $text->where(fn (Builder $fields) => $fields
                            ->where(fn (Builder $names) => $this->evidence($names, 'name', false, $this->labelledOnly))
                            ->orWhere(fn (Builder $summaries) => $this->evidence($summaries, 'summary', false, true))
                            ->orWhere(fn (Builder $descriptions) => $this->evidence($descriptions, 'description', false, true))));
                });
        });
    }

    private function declaredBareUnit(Builder $attribute): void
    {
        $units = array_values(array_unique(array_map(self::key(...), $this->bareUnits)));
        $attribute->whereRaw(self::compact('unit').' IN ('.implode(',', array_fill(0, count($units), '?')).')', $units);
    }

    public function requiresMeasuredUnit(): bool
    {
        return $this->bareUnits !== [];
    }

    private function bareOnly(Builder $query, string $column): void
    {
        $expression = self::normalizedColumn($query, $column);
        $values = array_map(fn (string $value) => ' '.self::normalized($value).' ', $this->bare);
        $query->whereRaw($expression.' IN ('.implode(',', array_fill(0, count($values), '?')).')', $values);
    }

    private function evidence(Builder $query, string $column, bool $structured, bool $labelled = false): void
    {
        $expression = self::normalizedColumn($query, $column);
        $patterns = [];
        foreach ($this->tokens as $token) {
            if ($labelled) {
                foreach ($this->labels as $label) {
                    $patterns[] = '% '.self::normalized($label).' '.self::normalized($token).' %';
                }
            } else {
                $patterns[] = '% '.self::normalized($token).' %';
            }
        }
        $query->where(function (Builder $positive) use ($expression, $structured, $patterns) {
            // One bound regex on MySQL/MariaDB instead of hundreds of
            // repeated transformations of long descriptions.
            if (in_array($positive->getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                $alternatives = array_map(fn ($pattern) => preg_quote(trim($pattern, '%'), '~'), array_unique($patterns));
                $positive->orWhereRaw($expression.' REGEXP ?', ['('.implode('|', $alternatives).')']);
            } else {
                foreach (array_unique($patterns) as $pattern) {
                    $positive->orWhereRaw($expression.' LIKE ?', [$pattern]);
                }
            }
            if ($structured) {
                foreach ($this->bare as $value) {
                    $positive->orWhereRaw($expression.' = ?', [' '.self::normalized($value).' ']);
                }
            }
        });
        foreach ($this->negative as $negative) {
            $query->whereRaw($expression.' NOT LIKE ?', ['% '.self::normalized($negative).' %']);
        }
    }

    private static function normalizedColumn(Builder $query, string $column): string
    {
        $column = $query->getQuery()->getGrammar()->wrap($column);
        $sql = "LOWER(COALESCE($column, ''))";
        foreach (['-', '_', '(', ')', ',', ':', ';', '.', '/', '<', '>'] as $separator) {
            $sql = "REPLACE($sql, '$separator', ' ')";
        }
        $sql = "REPLACE(REPLACE($sql, '  ', ' '), '  ', ' ')";
        return $query->getConnection()->getDriverName() === 'sqlite' ? "(' ' || TRIM($sql) || ' ')" : "CONCAT(' ', TRIM($sql), ' ')";
    }

    private static function compact(string $column): string
    {
        return "LOWER(REPLACE(REPLACE(REPLACE($column, ' ', ''), '-', ''), '_', ''))";
    }

    private static function normalized(string $text): string
    {
        return trim((string) preg_replace('/[\s_\-(),:;.\/<>]+/u', ' ', mb_strtolower($text)));
    }

    private static function key(string $text): string
    {
        return mb_strtolower(str_replace([' ', '-', '_'], '', trim($text)));
    }

    private static function is(string $value, array $names): bool
    {
        return in_array($value, array_map(self::key(...), $names), true);
    }
}
