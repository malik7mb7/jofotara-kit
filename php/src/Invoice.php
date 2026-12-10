<?php

declare(strict_types=1);

namespace Jofotara;

/** Builds the UBL 2.1 XML described in the ISTD technical guide, version 1.5. */
final class Invoice
{
    public const KINDS = ['income' => '1', 'sales' => '2', 'special' => '3'];
    public const SCOPES = ['local' => '0', 'export' => '1', 'development' => '2', 'transit' => '3', 'foreign' => '4', 'freezone' => '5'];
    public const PAYMENTS = ['cash' => '1', 'receivable' => '2'];
    public const ID_TYPES = ['NIN', 'PN', 'TN'];
    public const GOVERNORATES = [
        'JO-AJ', 'JO-AM', 'JO-AQ', 'JO-AT', 'JO-AZ', 'JO-BA', 'JO-IR', 'JO-JA', 'JO-KA', 'JO-MA', 'JO-MD', 'JO-MN',
    ];
    public const TAX_RATES = [0, 1, 2, 3, 4, 5, 7, 8, 10, 16];

    /** A cash invoice above this total needs the buyer's name. */
    private const NAME_THRESHOLD = 10_000 * Decimal::SCALE;
    /** The difference ISTD tolerates, 0.001. */
    private const TOLERANCE = 1_000_000;

    private const KEYS = [
        'invoice' => ['number', 'uuid', 'date', 'counter', 'kind', 'scope', 'payment', 'note', 'seller', 'buyer', 'lines', 'returnOf'],
        'seller' => ['taxNumber', 'name', 'incomeSourceSequence'],
        'buyer' => ['idType', 'id', 'name', 'postalCode', 'governorate', 'phone'],
        'line' => ['id', 'name', 'quantity', 'unitPrice', 'discount', 'taxRate', 'taxCategory', 'specialTax'],
        'returnOf' => ['number', 'uuid', 'total', 'reason'],
    ];

    /**
     * Check the input and build the invoice.
     *
     * @param array<string, mixed> $input See the README for the keys.
     * @return array{xml: string, totals: array{taxExclusive: string, discount: string, specialTax: string, tax: string, payable: string}}
     * @throws JofotaraError
     */
    public static function build(array $input): array
    {
        $raw = self::object($input, 'invoice', self::KEYS['invoice']);
        $kind = self::choice($raw['kind'] ?? null, 'kind', self::KINDS, null);
        $scope = self::choice($raw['scope'] ?? null, 'scope', self::SCOPES, 'local');
        $payment = self::choice($raw['payment'] ?? null, 'payment', self::PAYMENTS, 'cash');
        $number = self::text($raw['number'] ?? null, 'number', true, 100);
        $uuid = self::uuid($raw['uuid'] ?? null, 'uuid');
        $date = self::date($raw['date'] ?? null, 'date');
        $counter = self::whole($raw['counter'] ?? null);
        // 2^53 - 1, the same bound as the JavaScript and Python libraries.
        if (!is_int($counter) || $counter < 1 || $counter > 9_007_199_254_740_991) {
            throw new JofotaraError('counter', 'must be a whole number from 1');
        }
        $note = self::text($raw['note'] ?? null, 'note', false);

        $seller = self::object($raw['seller'] ?? null, 'seller', self::KEYS['seller']);
        $taxNumber = self::digits($seller['taxNumber'] ?? null, 'seller.taxNumber');
        $sellerName = self::text($seller['name'] ?? null, 'seller.name');
        $sequence = self::digits($seller['incomeSourceSequence'] ?? null, 'seller.incomeSourceSequence');

        $original = null;
        if (!self::absent($raw['returnOf'] ?? null)) {
            $r = self::object($raw['returnOf'], 'returnOf', self::KEYS['returnOf']);
            $original = [
                'number' => self::text($r['number'] ?? null, 'returnOf.number', true, 100),
                'uuid' => self::uuid($r['uuid'] ?? null, 'returnOf.uuid'),
                'total' => Decimal::parse($r['total'] ?? null, 'returnOf.total'),
                'reason' => self::text($r['reason'] ?? null, 'returnOf.reason'),
            ];
            if ($original['total'] === 0) {
                throw new JofotaraError('returnOf.total', 'must be above 0');
            }
        }

        $buyer = self::buyer($raw['buyer'] ?? null, $scope);
        $lines = self::lines($raw['lines'] ?? null, $kind, $scope, $original !== null);
        $sum = static function (string $key) use ($lines): int {
            $total = 0;
            foreach ($lines as $line) {
                $total = Decimal::check($total + $line[$key], 'lines');
            }
            return $total;
        };
        $taxExclusive = $sum('gross');
        $discount = $sum('discount');
        $special = $sum('special');
        $tax = $sum('general');
        $payable = $sum('total');

        if ($buyer['name'] === '' && ($payment === 'receivable' || $payable > self::NAME_THRESHOLD)) {
            throw new JofotaraError('buyer.name', 'is required for a receivable invoice or a total above 10,000 JOD');
        }
        if ($original !== null && $payable > $original['total'] + self::TOLERANCE) {
            throw new JofotaraError('returnOf.total', 'the return is larger than the original invoice');
        }

        $body = [
            self::el('cbc:ProfileID', 'reporting:1.0'),
            self::el('cbc:ID', $number),
            self::el('cbc:UUID', $uuid),
            self::el('cbc:IssueDate', $date),
            self::el(
                'cbc:InvoiceTypeCode',
                $original !== null ? '381' : '388',
                ' name="' . self::SCOPES[$scope] . self::PAYMENTS[$payment] . self::KINDS[$kind] . '"',
            ),
            $note === '' ? '' : self::el('cbc:Note', $note),
            self::el('cbc:DocumentCurrencyCode', 'JOD'),
            self::el('cbc:TaxCurrencyCode', 'JOD'),
            $original === null ? '' : self::el('cac:BillingReference', [
                self::el('cac:InvoiceDocumentReference', [
                    self::el('cbc:ID', $original['number']),
                    self::el('cbc:UUID', $original['uuid']),
                    self::el('cbc:DocumentDescription', Decimal::format($original['total'])),
                ]),
            ]),
            self::el('cac:AdditionalDocumentReference', [self::el('cbc:ID', 'ICV'), self::el('cbc:UUID', (string) $counter)]),
            self::el('cac:AccountingSupplierParty', [
                self::el('cac:Party', [
                    self::el('cac:PostalAddress', [self::el('cac:Country', [self::el('cbc:IdentificationCode', 'JO')])]),
                    self::el('cac:PartyTaxScheme', [
                        self::el('cbc:CompanyID', $taxNumber),
                        self::el('cac:TaxScheme', [self::el('cbc:ID', 'VAT')]),
                    ]),
                    self::el('cac:PartyLegalEntity', [self::el('cbc:RegistrationName', $sellerName)]),
                ]),
            ]),
            self::customer($buyer),
            self::el('cac:SellerSupplierParty', [
                self::el('cac:Party', [self::el('cac:PartyIdentification', [self::el('cbc:ID', $sequence)])]),
            ]),
            $original === null ? '' : self::el('cac:PaymentMeans', [
                self::el('cbc:PaymentMeansCode', '10', ' listID="UN/ECE 4461"'),
                self::el('cbc:InstructionNote', $original['reason']),
            ]),
            self::allowance('discount', $discount),
            $kind === 'income' ? '' : self::el('cac:TaxTotal', [self::money('cbc:TaxAmount', $tax)]),
            self::el('cac:LegalMonetaryTotal', [
                self::money('cbc:TaxExclusiveAmount', $taxExclusive),
                self::money('cbc:TaxInclusiveAmount', $payable),
                self::money('cbc:AllowanceTotalAmount', $discount),
                self::money('cbc:PayableAmount', $payable),
            ]),
        ];
        foreach ($lines as $line) {
            $body[] = self::line($line, $kind, $original !== null);
        }

        // The guide wants the whole opening tag on one line.
        $root = self::el(
            'Invoice',
            $body,
            ' xmlns="urn:oasis:names:specification:ubl:schema:xsd:Invoice-2"'
            . ' xmlns:cac="urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2"'
            . ' xmlns:cbc="urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2"'
            . ' xmlns:ext="urn:oasis:names:specification:ubl:schema:xsd:CommonExtensionComponents-2"',
        );

        return [
            'xml' => '<?xml version="1.0" encoding="UTF-8"?>' . $root,
            'totals' => [
                'taxExclusive' => Decimal::format($taxExclusive),
                'discount' => Decimal::format($discount),
                'specialTax' => Decimal::format($special),
                'tax' => Decimal::format($tax),
                'payable' => Decimal::format($payable),
            ],
        ];
    }

    private static function absent(mixed $value): bool
    {
        return $value === null || $value === '';
    }

    /**
     * @param list<string> $keys
     * @return array<string, mixed>
     */
    private static function object(mixed $value, string $field, array $keys): array
    {
        // An empty PHP array is both an empty object and an empty list.
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new JofotaraError($field, 'must be an object');
        }
        foreach (array_keys($value) as $key) {
            // A misspelled "discount" must not be silently ignored.
            if (!in_array((string) $key, $keys, true)) {
                throw new JofotaraError($field === 'invoice' ? (string) $key : "{$field}.{$key}", 'is not a known field');
            }
        }
        return $value;
    }

    /** Free text: line breaks become spaces, characters XML cannot hold are refused. */
    private static function text(mixed $value, string $field, bool $required = true, int $max = 1000): string
    {
        if ($value !== null && !is_string($value)) {
            throw new JofotaraError($field, 'must be a string');
        }
        $value ??= '';
        if (preg_match('//u', $value) !== 1) {
            throw new JofotaraError($field, 'is not valid UTF-8');
        }
        $clean = trim((string) preg_replace('/[\t\r\n]+/', ' ', $value), ' ');
        if (preg_match('/[\x{00}-\x{08}\x{0B}\x{0C}\x{0E}-\x{1F}\x{FFFE}\x{FFFF}]/u', $clean) === 1) {
            throw new JofotaraError($field, 'contains a character that XML cannot hold');
        }
        if (preg_match_all('/./us', $clean) > $max) {
            throw new JofotaraError($field, "is longer than {$max} characters");
        }
        if ($required && $clean === '') {
            throw new JofotaraError($field, 'is required');
        }
        return $clean;
    }

    private static function matching(mixed $value, string $field, string $pattern, string $message): string
    {
        if (!is_string($value) || preg_match($pattern, $value) !== 1) {
            throw new JofotaraError($field, $message);
        }
        return $value;
    }

    private static function digits(mixed $value, string $field): string
    {
        return self::matching($value, $field, '/^[0-9]{1,30}$/D', 'must be a string of digits');
    }

    private static function uuid(mixed $value, string $field): string
    {
        $pattern = '/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/D';
        return self::matching($value, $field, $pattern, 'must be a UUID');
    }

    /** @param array<string, string> $map */
    private static function choice(mixed $value, string $field, array $map, ?string $fallback): string
    {
        $key = self::absent($value) ? $fallback : $value;
        if (!is_string($key) || !array_key_exists($key, $map)) {
            throw new JofotaraError($field, 'must be one of: ' . implode(', ', array_keys($map)));
        }
        return $key;
    }

    private static function date(mixed $value, string $field): string
    {
        $date = self::matching($value, $field, '/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', 'must be a date as yyyy-mm-dd');
        [$year, $month, $day] = array_map('intval', explode('-', $date));
        if ($year < 2000 || !checkdate($month, $day, $year)) {
            throw new JofotaraError($field, 'is not a real date');
        }
        return $date;
    }

    /** JSON may write a whole number as 1.0; JavaScript cannot tell the two apart. */
    private static function whole(mixed $value): mixed
    {
        $integral = is_float($value) && abs($value) <= 9_007_199_254_740_991 && floor($value) === $value;
        return $integral ? (int) $value : $value;
    }

    /** @return array{rate: int, category: string, special: int}|null */
    private static function tax(array $raw, string $field, string $kind, string $scope): ?array
    {
        if ($kind === 'income') {
            foreach (['taxRate', 'taxCategory', 'specialTax'] as $key) {
                if (!self::absent($raw[$key] ?? null)) {
                    throw new JofotaraError("{$field}.{$key}", 'is not allowed on an income invoice');
                }
            }
            return null;
        }
        if ($kind === 'sales' && !self::absent($raw['specialTax'] ?? null)) {
            throw new JofotaraError("{$field}.specialTax", 'is only allowed when kind is special');
        }
        if (self::absent($raw['taxRate'] ?? null)) {
            throw new JofotaraError("{$field}.taxRate", 'is required (use 0 for no tax)');
        }
        $scaled = Decimal::parse($raw['taxRate'], "{$field}.taxRate");
        $rate = intdiv($scaled, Decimal::SCALE);
        if ($scaled % Decimal::SCALE !== 0 || !in_array($rate, self::TAX_RATES, true)) {
            throw new JofotaraError("{$field}.taxRate", 'must be one of: ' . implode(', ', self::TAX_RATES));
        }
        $category = self::absent($raw['taxCategory'] ?? null) ? null : $raw['taxCategory'];
        if ($scope !== 'local') {
            if ($rate !== 0) {
                throw new JofotaraError("{$field}.taxRate", 'must be 0 when scope is not local');
            }
            $category ??= 'O';
            if ($category !== 'O') {
                throw new JofotaraError("{$field}.taxCategory", 'must be O when scope is not local');
            }
        } elseif ($rate === 0) {
            if ($category !== 'Z' && $category !== 'O') {
                throw new JofotaraError("{$field}.taxCategory", 'is required for a 0 rate: Z (exempt) or O (zero rated)');
            }
        } else {
            $category ??= 'S';
            if ($category !== 'S') {
                throw new JofotaraError("{$field}.taxCategory", 'must be S for a rate above 0');
            }
        }
        $special = 0;
        if ($kind === 'special') {
            if (self::absent($raw['specialTax'] ?? null)) {
                throw new JofotaraError("{$field}.specialTax", 'is required (use 0 for none)');
            }
            $special = Decimal::parse($raw['specialTax'], "{$field}.specialTax");
        }
        return ['rate' => $rate, 'category' => $category, 'special' => $special];
    }

    /** @return list<array<string, mixed>> */
    private static function lines(mixed $list, string $kind, string $scope, bool $isReturn): array
    {
        if (!is_array($list) || $list === [] || !array_is_list($list)) {
            throw new JofotaraError('lines', 'must be a list with at least one line');
        }
        if (count($list) > 1000) {
            throw new JofotaraError('lines', 'has more than 1000 lines');
        }
        $seen = [];
        $lines = [];
        foreach ($list as $index => $item) {
            $field = "lines[{$index}]";
            $raw = self::object($item, $field, self::KEYS['line']);
            $id = $raw['id'] ?? null;
            if (self::absent($id)) {
                if ($isReturn) {
                    throw new JofotaraError("{$field}.id", 'is required on a return: use the ID from the original invoice');
                }
                $id = $index + 1;
            }
            $id = self::whole($id);
            if (is_int($id) && $id > 0 && $id <= 9_007_199_254_740_991) {
                $id = (string) $id;
            }
            $id = self::text($id, "{$field}.id", true, 50);
            if (isset($seen["#{$id}"])) {
                throw new JofotaraError("{$field}.id", 'is repeated; line IDs must be unique');
            }
            $seen["#{$id}"] = true;

            $name = self::text($raw['name'] ?? null, "{$field}.name");
            $quantity = Decimal::parse($raw['quantity'] ?? null, "{$field}.quantity");
            if ($quantity === 0) {
                throw new JofotaraError("{$field}.quantity", 'must be above 0');
            }
            $unitPrice = Decimal::parse($raw['unitPrice'] ?? null, "{$field}.unitPrice");
            if ($unitPrice === 0) {
                throw new JofotaraError("{$field}.unitPrice", 'must be above 0');
            }
            $gross = Decimal::multiply($quantity, $unitPrice, $field);
            $discount = self::absent($raw['discount'] ?? null) ? 0 : Decimal::parse($raw['discount'], "{$field}.discount");
            if ($discount > $gross) {
                throw new JofotaraError("{$field}.discount", 'is larger than quantity x unit price');
            }
            $net = $gross - $discount;

            $tax = self::tax($raw, $field, $kind, $scope);
            $special = $tax['special'] ?? 0;
            $general = $tax === null ? 0 : Decimal::percentOf($net + $special, $tax['rate']);
            $total = Decimal::check($net + $special + $general, $field);
            $lines[] = compact('id', 'name', 'quantity', 'unitPrice', 'gross', 'discount', 'net', 'tax', 'special', 'general', 'total');
        }
        return $lines;
    }

    /** @return array<string, string> */
    private static function buyer(mixed $value, string $scope): array
    {
        $raw = self::absent($value) ? [] : self::object($value, 'buyer', self::KEYS['buyer']);
        $hasId = !self::absent($raw['id'] ?? null);
        if ($hasId && self::absent($raw['idType'] ?? null)) {
            throw new JofotaraError('buyer.idType', 'is required with buyer.id');
        }
        $idType = self::absent($raw['idType'] ?? null) ? 'NIN' : $raw['idType'];
        if (!in_array($idType, self::ID_TYPES, true)) {
            throw new JofotaraError('buyer.idType', 'must be one of: ' . implode(', ', self::ID_TYPES));
        }
        $optional = static fn (string $key, string $pattern, string $message): string => self::absent($raw[$key] ?? null)
            ? ''
            : self::matching($raw[$key], "buyer.{$key}", $pattern, $message);
        $buyer = [
            'idType' => $idType,
            'id' => $hasId ? self::digits($raw['id'], 'buyer.id') : '',
            'name' => self::text($raw['name'] ?? null, 'buyer.name', false),
            'postalCode' => $optional('postalCode', '/^[0-9A-Za-z]{1,5}$/D', 'must be at most 5 letters or digits'),
            'governorate' => self::absent($raw['governorate'] ?? null) ? '' : $raw['governorate'],
            'phone' => $optional('phone', '/^[0-9]{9,14}$/D', 'must be 9 to 14 digits'),
        ];
        if ($buyer['governorate'] !== '' && !in_array($buyer['governorate'], self::GOVERNORATES, true)) {
            throw new JofotaraError('buyer.governorate', 'must be one of: ' . implode(', ', self::GOVERNORATES));
        }
        if ($scope === 'development' && ($buyer['idType'] !== 'TN' || $buyer['id'] === '')) {
            throw new JofotaraError('buyer.id', "a development area invoice needs the buyer's tax number (idType TN)");
        }
        return $buyer;
    }

    /**
     * An element.
     *
     * @param string|list<string> $body Text (escaped here) or a list of child elements.
     */
    private static function el(string $name, string|array $body, string $attributes = ''): string
    {
        $inner = is_array($body)
            ? implode('', $body)
            : str_replace(['&', '<', '>', '"'], ['&amp;', '&lt;', '&gt;', '&quot;'], $body);
        return "<{$name}{$attributes}>{$inner}</{$name}>";
    }

    private static function money(string $name, int $value): string
    {
        return self::el($name, Decimal::format($value), ' currencyID="JO"');
    }

    private static function subtotal(?int $taxable, int $amount, string $category, ?int $percent, string $scheme): string
    {
        return self::el('cac:TaxSubtotal', [
            $taxable === null ? '' : self::money('cbc:TaxableAmount', $taxable),
            self::money('cbc:TaxAmount', $amount),
            self::el('cac:TaxCategory', [
                self::el('cbc:ID', $category, ' schemeAgencyID="6" schemeID="UN/ECE 5305"'),
                $percent === null ? '' : self::el('cbc:Percent', Decimal::format($percent * Decimal::SCALE)),
                self::el('cac:TaxScheme', [self::el('cbc:ID', $scheme, ' schemeAgencyID="6" schemeID="UN/ECE 5153"')]),
            ]),
        ]);
    }

    private static function allowance(string $reason, int $amount): string
    {
        return self::el('cac:AllowanceCharge', [
            self::el('cbc:ChargeIndicator', 'false'),
            self::el('cbc:AllowanceChargeReason', $reason),
            self::money('cbc:Amount', $amount),
        ]);
    }

    private static function line(array $line, string $kind, bool $isReturn): string
    {
        $taxTotal = '';
        if ($line['tax'] !== null) {
            // The guide's templates put TaxableAmount on special invoices and on general sales returns.
            $taxable = $kind === 'special' || $isReturn ? $line['net'] : null;
            $taxTotal = self::el('cac:TaxTotal', [
                self::money('cbc:TaxAmount', $line['general']),
                self::money('cbc:RoundingAmount', $line['total']),
                $kind === 'special' ? self::subtotal($taxable, $line['special'], 'S', null, 'OTH') : '',
                self::subtotal($taxable, $line['general'], $line['tax']['category'], $line['tax']['rate'], 'VAT'),
            ]);
        }
        return self::el('cac:InvoiceLine', [
            self::el('cbc:ID', $line['id']),
            self::el('cbc:InvoicedQuantity', Decimal::format($line['quantity']), ' unitCode="PCE"'),
            self::money('cbc:LineExtensionAmount', $line['net']),
            $taxTotal,
            self::el('cac:Item', [self::el('cbc:Name', $line['name'])]),
            self::el('cac:Price', [
                self::money('cbc:PriceAmount', $line['unitPrice']),
                $kind === 'sales' && $isReturn ? self::el('cbc:BaseQuantity', '1', ' unitCode="C62"') : '',
                self::allowance('DISCOUNT', $line['discount']),
            ]),
        ]);
    }

    /** @param array<string, string> $buyer */
    private static function customer(array $buyer): string
    {
        return self::el('cac:AccountingCustomerParty', [
            self::el('cac:Party', [
                self::el('cac:PartyIdentification', [self::el('cbc:ID', $buyer['id'], " schemeID=\"{$buyer['idType']}\"")]),
                self::el('cac:PostalAddress', [
                    $buyer['postalCode'] === '' ? '' : self::el('cbc:PostalZone', $buyer['postalCode']),
                    $buyer['governorate'] === '' ? '' : self::el('cbc:CountrySubentityCode', $buyer['governorate']),
                    self::el('cac:Country', [self::el('cbc:IdentificationCode', 'JO')]),
                ]),
                self::el('cac:PartyTaxScheme', [self::el('cac:TaxScheme', [self::el('cbc:ID', 'VAT')])]),
                self::el('cac:PartyLegalEntity', [self::el('cbc:RegistrationName', $buyer['name'])]),
            ]),
            $buyer['phone'] === '' ? '' : self::el('cac:AccountingContact', [self::el('cbc:Telephone', $buyer['phone'])]),
        ]);
    }
}
