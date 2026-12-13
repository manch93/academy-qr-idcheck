<?php
declare(strict_types=1);

function readCardImport(string $path, string $originalName): array
{
    return AcademyCardImport::read($path, $originalName);
}

final class AcademyCardImport
{
    private const MAX_UPLOAD = 5 * 1024 * 1024;
    private const MAX_EXPANDED = 32 * 1024 * 1024;
    private const MAX_XML = 16 * 1024 * 1024;
    private const MAX_ROWS = 100000;
    private const EXPORT_FIELDS = ['cardnumber', 'cardstatus', 'issuedate', 'validuntil', 'photofile'];
    private const ACCESS_FIELDS = ['cardnumber', 'cardstatus', 'issuedate', 'validtill', 'personkind', 'isarchived', 'studentcode'];
    private const IDENTITY_FIELDS = ['firstname', 'lastname', 'namearm', 'surnamearm', 'studentcode'];

    public static function read(string $path, string $originalName): array
    {
        $size = @filesize($path);
        if (!is_file($path) || $size === false || $size === 0 || $size > self::MAX_UPLOAD) {
            throw new InvalidArgumentException('Select a nonempty export no larger than 5 MiB.');
        }

        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if ($extension === 'csv') {
            return self::readCsv($path);
        }
        if ($extension === 'xlsx') {
            return self::readWorkbook($path);
        }
        throw new InvalidArgumentException('Select an .xlsx export or a UTF-8 .csv.');
    }

    private static function readCsv(string $path): array
    {
        $file = @fopen($path, 'rb');
        if ($file === false) {
            throw new InvalidArgumentException('The export could not be opened.');
        }
        try {
            // Consume an optional BOM before fgetcsv sees a quoted first header.
            if (fread($file, 3) !== "\xEF\xBB\xBF") {
                rewind($file);
            }
            $headerOffset = ftell($file);
            $line = fgets($file);
            fseek($file, $headerOffset);
            $delimiter = $line !== false && strpos($line, ';') !== false && strpos($line, ',') === false
                ? ';' : ',';
            return self::normalize(self::csvRows($file, $delimiter), null);
        } finally {
            fclose($file);
        }
    }

    private static function csvRows($file, string $delimiter): Generator
    {
        $line = 0;
        while (($cells = fgetcsv($file, 0, $delimiter, '"', '')) !== false) {
            foreach ($cells as $cell) {
                if ($cell !== null && preg_match('//u', $cell) !== 1) {
                    throw new InvalidArgumentException('The CSV must be encoded as UTF-8.');
                }
            }
            yield ++$line => $cells;
        }
        if (!feof($file)) {
            throw new InvalidArgumentException('The CSV could not be read completely.');
        }
    }

    private static function readWorkbook(string $path): array
    {
        if (!class_exists(ZipArchive::class) || !class_exists(XMLReader::class) || !class_exists(DOMDocument::class)) {
            throw new InvalidArgumentException('The server needs PHP ZIP, XMLReader and DOM to open Excel exports.');
        }
        $zip = new ZipArchive();
        if (@$zip->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
            throw new InvalidArgumentException('Invalid or unreadable Excel workbook.');
        }

        $previousErrors = libxml_use_internal_errors(true);
        try {
            self::checkArchive($zip);
            $workbook = self::xmlDocument(self::zipPart($zip, 'xl/workbook.xml', 1024 * 1024));
            $relations = self::xmlDocument(self::zipPart($zip, 'xl/_rels/workbook.xml.rels', 1024 * 1024));
            $sheet = $workbook->getElementsByTagNameNS('*', 'sheet')->item(0);
            if (!$sheet instanceof DOMElement) {
                throw new InvalidArgumentException('The workbook contains no sheet.');
            }
            $sheetId = $sheet->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id');
            if ($sheetId === '') {
                $sheetId = $sheet->getAttributeNS('http://purl.oclc.org/ooxml/officeDocument/relationships', 'id');
            }
            $sheetPart = null;
            $sharedPart = null;
            foreach ($relations->getElementsByTagNameNS('*', 'Relationship') as $relation) {
                $type = $relation->getAttribute('Type');
                if ($sheetId !== '' && $relation->getAttribute('Id') === $sheetId && substr($type, -10) === '/worksheet') {
                    $sheetPart = self::resolvePart($relation);
                } elseif (substr($type, -14) === '/sharedStrings') {
                    $sharedPart = self::resolvePart($relation);
                }
            }
            if ($sheetPart === null) {
                throw new InvalidArgumentException('The workbook does not link to a readable first worksheet.');
            }
            $properties = $workbook->getElementsByTagNameNS('*', 'workbookPr')->item(0);
            $date1904 = $properties instanceof DOMElement
                && in_array(strtolower($properties->getAttribute('date1904')), ['1', 'true'], true);
            $sharedPart = $sharedPart ?? ($zip->locateName('xl/sharedStrings.xml') === false ? null : 'xl/sharedStrings.xml');
            $shared = [];
            if ($sharedPart !== null) {
                foreach (self::xmlElements(self::zipPart($zip, $sharedPart, self::MAX_XML), 'si') as $value) {
                    if (count($shared) >= 500000) {
                        throw new InvalidArgumentException('The workbook exceeds the supported shared text limit.');
                    }
                    $shared[] = self::spreadsheetText($value);
                }
            }
            $rows = self::worksheetRows(self::zipPart($zip, $sheetPart, self::MAX_XML), $shared);
            return self::normalize($rows, $date1904);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previousErrors);
            $zip->close();
        }
    }

    private static function checkArchive(ZipArchive $zip): void
    {
        if ($zip->numFiles > 1024) {
            throw new InvalidArgumentException('The workbook has too many archive entries.');
        }
        $total = 0;
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $entry = $zip->statIndex($index);
            if ($entry === false || $entry['size'] < 0 || $entry['size'] > self::MAX_EXPANDED - $total) {
                throw new InvalidArgumentException('The expanded workbook exceeds 32 MiB.');
            }
            $total += $entry['size'];
        }
    }

    private static function resolvePart(DOMElement $relation): string
    {
        $target = $relation->getAttribute('Target');
        $part = substr($target, 0, 1) === '/' ? substr($target, 1) : 'xl/' . $target;
        if (strtolower($relation->getAttribute('TargetMode')) === 'external'
            || preg_match('~\Axl/(?:[A-Za-z0-9_.-]+/)*[A-Za-z0-9_.-]+\.xml\z~', $part) !== 1
            || array_intersect(explode('/', $part), ['.', '..'])) {
            throw new InvalidArgumentException('The workbook links to an unsupported archive path.');
        }
        return $part;
    }

    private static function zipPart(ZipArchive $zip, string $name, int $limit): string
    {
        $part = $zip->statName($name);
        if ($part === false || $part['size'] <= 0 || $part['size'] > $limit) {
            throw new InvalidArgumentException('A required workbook part is missing or too large.');
        }
        $stream = @$zip->getStream($name);
        if ($stream === false) {
            throw new InvalidArgumentException('A required workbook part could not be opened.');
        }
        try {
            $text = @stream_get_contents($stream, $part['size'] + 1);
            if (!is_string($text) || strlen($text) !== $part['size']) {
                throw new InvalidArgumentException('A required workbook part could not be read completely.');
            }
            return $text;
        } finally {
            fclose($stream);
        }
    }

    private static function xmlDocument(string $xml): DOMDocument
    {
        $document = new DOMDocument();
        $document->resolveExternals = false;
        $document->substituteEntities = false;
        if (!$document->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT) || $document->doctype !== null) {
            throw new InvalidArgumentException('Invalid workbook XML or unsupported document type.');
        }
        return $document;
    }

    private static function xmlElements(string $xml, string $element): Generator
    {
        $reader = new XMLReader();
        libxml_clear_errors();
        if (!$reader->XML($xml, null, LIBXML_NONET | LIBXML_COMPACT)) {
            throw new InvalidArgumentException('The workbook contains unreadable XML.');
        }
        try {
            $reader->setParserProperty(XMLReader::LOADDTD, false);
            $reader->setParserProperty(XMLReader::SUBST_ENTITIES, false);
            while ($reader->read()) {
                if ($reader->nodeType === XMLReader::DOC_TYPE) {
                    throw new InvalidArgumentException('Workbook document types are not allowed.');
                }
                if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === $element) {
                    $node = $reader->expand();
                    if (!$node instanceof DOMElement) {
                        throw new InvalidArgumentException('The workbook contains invalid XML.');
                    }
                    yield $node;
                }
            }
            if (libxml_get_last_error() !== false) {
                throw new InvalidArgumentException('The workbook contains invalid XML.');
            }
        } finally {
            $reader->close();
        }
    }

    private static function spreadsheetText(DOMElement $node): string
    {
        $value = '';
        foreach ($node->childNodes as $child) {
            if (!$child instanceof DOMElement) {
                continue;
            }
            if ($child->localName === 't') {
                $value .= $child->textContent;
            } elseif ($child->localName === 'r') {
                $text = $child->getElementsByTagNameNS('*', 't')->item(0);
                $value .= $text === null ? '' : $text->textContent;
            }
        }
        return $value;
    }

    private static function worksheetRows(string $sheet, array $shared): Generator
    {
        $rowNumber = 0;
        foreach (self::xmlElements($sheet, 'row') as $row) {
            $reference = $row->getAttribute('r');
            $rowNumber = ctype_digit($reference) && strlen($reference) <= 7 ? (int) $reference : $rowNumber + 1;
            $cells = [];
            $index = -1;
            foreach ($row->childNodes as $cell) {
                if (!$cell instanceof DOMElement || $cell->localName !== 'c') {
                    continue;
                }
                $coordinate = $cell->getAttribute('r');
                if ($coordinate === '') {
                    $index++;
                } elseif (preg_match('/\A([A-Z]{1,3})[1-9][0-9]{0,6}\z/', $coordinate, $match) === 1) {
                    $index = 0;
                    foreach (str_split($match[1]) as $letter) {
                        $index = $index * 26 + ord($letter) - 64;
                    }
                    $index--;
                } else {
                    throw new InvalidArgumentException('The workbook contains an invalid cell reference.');
                }
                if ($index > 16383 || array_key_exists($index, $cells)) {
                    throw new InvalidArgumentException('The workbook contains an invalid or duplicate cell.');
                }
                $value = $cell->getElementsByTagNameNS('*', 'v')->item(0);
                $text = $value === null ? '' : $value->textContent;
                $type = $cell->getAttribute('t');
                if ($type === 's') {
                    if (!ctype_digit($text) || strlen($text) > 6 || !array_key_exists((int) $text, $shared)) {
                        throw new InvalidArgumentException('The workbook contains an invalid shared string reference.');
                    }
                    $text = $shared[(int) $text];
                } elseif ($type === 'inlineStr') {
                    $inline = $cell->getElementsByTagNameNS('*', 'is')->item(0);
                    $text = $inline instanceof DOMElement ? self::spreadsheetText($inline) : '';
                }
                $cells[$index] = $text;
            }
            yield $rowNumber => $cells;
        }
    }

    private static function normalize(iterable $rows, ?bool $date1904): array
    {
        $columns = null;
        $cards = [];
        $numbers = [];
        $skippedStaff = 0;
        $skippedNoCard = 0;
        $scanned = 0;
        $access = false;
        foreach ($rows as $rowNumber => $row) {
            if (++$scanned > self::MAX_ROWS + 1) {
                throw new InvalidArgumentException('The export exceeds 100,000 data rows.');
            }
            if (!array_filter($row, static function ($value): bool { return trim((string) $value) !== ''; })) {
                continue;
            }
            if ($columns === null) {
                $columns = [];
                $knownFields = array_merge(self::EXPORT_FIELDS, self::ACCESS_FIELDS, self::IDENTITY_FIELDS);
                foreach ($row as $index => $value) {
                    $key = preg_replace('/[\s_]+/', '', strtolower(trim((string) $value)));
                    if (in_array($key, $knownFields, true)) {
                        if (isset($columns[$key])) {
                            throw new InvalidArgumentException('The export has a duplicate required column.');
                        }
                        $columns[$key] = $index;
                    }
                }
                $access = !array_diff(self::ACCESS_FIELDS, array_keys($columns));
                if (!$access && array_diff(self::EXPORT_FIELDS, array_keys($columns))) {
                    throw new InvalidArgumentException('Use the Access People export or the dedicated verification export.');
                }
                continue;
            }

            $column = static function (string $name, bool $trim = true) use ($row, $columns): string {
                $value = isset($columns[$name]) ? (string) ($row[$columns[$name]] ?? '') : '';
                return $trim ? trim($value) : $value;
            };
            $number = $column('cardnumber');
            $kind = strtoupper($column('personkind'));
            if ($access && $kind === 'STAFF') {
                $skippedStaff++;
                continue;
            }
            if ($access && $number === '') {
                $skippedNoCard++;
                continue;
            }
            $fail = static function (string $message) use ($rowNumber): void {
                throw new InvalidArgumentException('Row ' . $rowNumber . ': ' . $message);
            };
            if ($access && $kind !== 'STUDENT') {
                $fail('PersonKind must be STUDENT or STAFF.');
            }
            if (preg_match('/\A[0-9]{9}\z/', $number) !== 1 || isset($numbers[$number])) {
                $fail('Card_number must contain nine unique digits. Keep this column as text to preserve leading zeros.');
            }

            $status = strtoupper($column('cardstatus'));
            if (!in_array($status, ['ACTIVE', 'REVOKED'], true)) {
                $fail('CardStatus must be ACTIVE or REVOKED.');
            }
            if ($access) {
                $archived = strtolower($column('isarchived'));
                if (!in_array($archived, ['true', '-1', '1', 'false', '0'], true)) {
                    $fail('IsArchived must be true or false.');
                }
                if (in_array($archived, ['true', '-1', '1'], true)) {
                    $status = 'REVOKED';
                }
            }

            $issue = self::importDate($column('issuedate'), $date1904);
            $expiry = self::importDate($column($access ? 'validtill' : 'validuntil'), $date1904);
            if ($issue === null || $expiry === null || $issue > $expiry) {
                $fail('Invalid issue or expiry date.');
            }
            $code = $column('studentcode');
            $photo = $access ? (preg_match('/\A[0-9]{1,50}\z/', $code) === 1 ? $code . '.jpg' : '') : $column('photofile');
            if ($photo !== '' && preg_match('/\A[0-9]{1,50}\.(?:jpg|jpeg|png|webp)\z/i', $photo) !== 1) {
                $fail('Invalid photo filename.');
            }
            $firstName = $column($access ? 'namearm' : 'firstname', false);
            $lastName = $column($access ? 'surnamearm' : 'lastname', false);
            $studentCode = $column('studentcode', false);
            if (!$access && !isset($columns['studentcode']) && $photo !== '') {
                $studentCode = pathinfo($photo, PATHINFO_FILENAME);
            }
            if (preg_match('/\A.{0,100}\z/su', $firstName) !== 1 || preg_match('/\A.{0,100}\z/su', $lastName) !== 1) {
                $fail('First and last names must each be at most 100 characters.');
            }
            if (preg_match('/\A.{0,50}\z/su', $studentCode) !== 1) {
                $fail('Student code must be at most 50 characters.');
            }
            $numbers[$number] = true;
            $cards[] = [
                'number' => $number,
                'status' => $status,
                'issue_date' => $issue,
                'valid_until' => $expiry,
                'photo_file' => $photo,
                'first_name' => $firstName,
                'last_name' => $lastName,
                'student_code' => $studentCode,
            ];
        }
        if (!$cards) {
            throw new InvalidArgumentException('No student cards found. Previous records were kept.');
        }
        return [
            'cards' => $cards,
            'source' => $access ? 'access-people-export' : 'verification-export',
            'skipped_staff' => $skippedStaff,
            'skipped_no_card' => $skippedNoCard,
        ];
    }

    private static function importDate(string $text, ?bool $date1904): ?string
    {
        // OOXML date cells can contain ISO dates, ISO timestamps, or Excel serials.
        $candidate = $text;
        if ($date1904 !== null && preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T(?:[01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9](?:\.[0-9]+)?(?:Z|[+-][0-2][0-9]:[0-5][0-9])?\z/', $text) === 1) {
            $candidate = substr($text, 0, 10);
        }
        if (preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $candidate, $date) === 1) {
            return checkdate((int) $date[2], (int) $date[3], (int) $date[1]) ? $candidate : null;
        }
        if ($date1904 === null || preg_match('/\A[0-9]{1,7}(?:\.[0-9]+)?\z/', $text) !== 1) {
            return null;
        }
        $serial = (int) $text;
        if ($serial > 2958465 || (!$date1904 && ($serial < 1 || $serial === 60))) {
            return null;
        }
        $base = $date1904 ? '1904-01-01' : ($serial < 60 ? '1899-12-31' : '1899-12-30');
        $date = (new DateTimeImmutable($base, new DateTimeZone('UTC')))->modify('+' . $serial . ' days')->format('Y-m-d');
        return strlen($date) === 10 ? $date : null;
    }
}
