#requires -Version 5.1
<#
.SYNOPSIS
Exports student card verification data from Access using read-only DAO.
.EXAMPLE
.\Export-Verification.ps1 -DbPath 'C:\Academy\Cards.accdb' -OutputPath 'C:\Private\verification.csv'
.EXAMPLE
.\Export-Verification.ps1 -DbPath 'C:\Academy\Cards.accdb' -OutputPath 'C:\Private\verification.csv' -IncludeAdminFields
.NOTES
Requires Windows and the Access Database Engine (DAO.DBEngine.120) for the bitness
of this PowerShell process. The CSV is a private input to the verification service.
IncludeAdminFields adds the students' Armenian names and exact GTK codes.
#>
[CmdletBinding()]
param(
    [Parameter(Mandatory)][Alias('DatabasePath')][string]$DbPath,
    [Parameter(Mandatory)][Alias('CsvPath')][string]$OutputPath,
    [switch]$IncludeAdminFields
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

$databaseFile = Get-Item -LiteralPath $DbPath
if ($databaseFile -isnot [IO.FileInfo] -or $databaseFile.Extension -ine '.accdb') {
    throw 'DbPath must identify an existing .accdb file.'
}

$csvFile = $ExecutionContext.SessionState.Path.GetUnresolvedProviderPathFromPSPath($OutputPath)
$outputDirectory = [IO.Path]::GetDirectoryName($csvFile)
if ([IO.Path]::GetExtension($csvFile) -ine '.csv' -or -not [IO.Directory]::Exists($outputDirectory)) {
    throw 'OutputPath must identify a .csv file in an existing directory.'
}

$adminColumns = if ($IncludeAdminFields) { ', p.Name_arm, p.Surname_arm' } else { '' }
$query = @"
SELECT c.Card_number, c.CardStatus, c.Issue_date, c.Valid_till, p.Student_code, p.IsArchived$adminColumns
FROM Cards AS c INNER JOIN Persons AS p ON c.PersonID = p.PersonID
WHERE p.PersonKind = 'STUDENT'
ORDER BY c.Card_number
"@

$engine = $null
$database = $null
$records = $null
$writer = $null
$temporaryCsv = [IO.Path]::Combine($outputDirectory, [guid]::NewGuid().ToString() + '.tmp')
$seenNumbers = [Collections.Generic.HashSet[string]]::new([StringComparer]::Ordinal)
$culture = [Globalization.CultureInfo]::InvariantCulture

try {
    $engine = New-Object -ComObject DAO.DBEngine.120
    $database = $engine.OpenDatabase($databaseFile.FullName, $false, $true)
    # DAO value 4 opens a read-only snapshot.
    $records = $database.OpenRecordset($query, 4)
    $writer = [IO.StreamWriter]::new($temporaryCsv, $false, [Text.UTF8Encoding]::new($false))
    $header = 'card_number,card_status,issue_date,valid_until,photo_file'
    if ($IncludeAdminFields) { $header += ',first_name,last_name,student_code' }
    $writer.WriteLine($header)

    while (-not $records.EOF) {
        $number = [string]$records.Fields.Item('Card_number').Value
        if ($number -cnotmatch '\A[0-9]{9}\z' -or -not $seenNumbers.Add($number)) {
            throw 'Access contains an invalid or duplicate student card number. The CSV was not replaced.'
        }

        $status = ([string]$records.Fields.Item('CardStatus').Value).ToUpperInvariant()
        if ($status -cnotin @('ACTIVE', 'REVOKED')) {
            throw 'Access contains an unrecognized student card status. The CSV was not replaced.'
        }
        if ([bool]$records.Fields.Item('IsArchived').Value) { $status = 'REVOKED' }

        $issueDate = $records.Fields.Item('Issue_date').Value
        $validUntil = $records.Fields.Item('Valid_till').Value
        if ($issueDate -isnot [datetime] -or $validUntil -isnot [datetime] -or $validUntil.Date -lt $issueDate.Date) {
            throw 'Access contains an invalid student card date range. The CSV was not replaced.'
        }

        $code = ([string]$records.Fields.Item('Student_code').Value).Trim()
        $photoFile = if ($code -cmatch '\A[0-9]{1,50}\z') { $code + '.jpg' } else { '' }
        $columns = @($number, $status, $issueDate.ToString('yyyy-MM-dd', $culture),
            $validUntil.ToString('yyyy-MM-dd', $culture), $photoFile)
        if ($IncludeAdminFields) {
            foreach ($field in @('Name_arm', 'Surname_arm', 'Student_code')) {
                $value = [string]$records.Fields.Item($field).Value
                $columns += '"' + $value.Replace('"', '""') + '"'
            }
        }
        $writer.WriteLine($columns -join ',')
        $records.MoveNext()
    }

    $writer.Dispose()
    $writer = $null
    if ([IO.File]::Exists($csvFile)) {
        [IO.File]::Replace($temporaryCsv, $csvFile, [Management.Automation.Language.NullString]::Value)
    } else {
        [IO.File]::Move($temporaryCsv, $csvFile)
    }
} finally {
    if ($null -ne $writer) { $writer.Dispose() }
    if ($null -ne $records) {
        $records.Close()
        [void][Runtime.InteropServices.Marshal]::ReleaseComObject($records)
    }
    if ($null -ne $database) {
        $database.Close()
        [void][Runtime.InteropServices.Marshal]::ReleaseComObject($database)
    }
    if ($null -ne $engine) { [void][Runtime.InteropServices.Marshal]::ReleaseComObject($engine) }
    if ([IO.File]::Exists($temporaryCsv)) { [IO.File]::Delete($temporaryCsv) }
}
