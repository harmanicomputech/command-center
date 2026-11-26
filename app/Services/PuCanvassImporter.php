<?php

namespace App\Services;

use App\Models\Lga;
use App\Models\PollingUnit;
use App\Models\User;
use App\Models\Ward;
use App\Support\Aggregates;
use App\Support\Audit;
use App\Support\Phone;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Ramsey\Uuid\Uuid;

/**
 * PU canvass lists: the campaign's polling unit lists of people, onboarded
 * as voters under their LGA, ward and polling unit, labelled "PU canvass".
 *
 * CSV columns: lga, lga_code, ward, ward_code, pu, pu_code, name, phone.
 * The codes are INEC's numbering (Ivo 09, ward 01, PU 001). The register's
 * ward and polling unit with that number take the list's real name (the
 * bundled register only numbers them); ones the register lacks are added.
 *
 * The voters carry no support level (the lists don't record one), so they
 * stay out of zone shares, and no agent (so no points). Phones are encrypted
 * like every other; a number that isn't a Nigerian mobile is kept in the
 * notes, and people without one are kept too. Importing the same list again
 * adds nothing twice (each person's ID comes from their PU, name and phone).
 */
class PuCanvassImporter
{
    public const SOURCE = 'pu_canvass';

    public const CONSENT_VERSION = 'pu-list';

    public const MAX_ROWS = 30000;

    private const NAMESPACE = '3f6d1a2e-5b0c-4f7e-9a51-0c2b6d8e4a17';

    public function __construct(private PollingUnitImporter $register, private WardMatcher $matcher) {}

    /**
     * @return array{voters: int, already: int, wards_named: int, wards_added: int, units_named: int, units_added: int, no_phone: int, bad_phone: int, skipped: list<string>, skipped_total: int}
     */
    public function import(string $path, User $by): array
    {
        $rows = $this->read($path);
        $lgas = Lga::query()->get()->keyBy(fn (Lga $lga) => Str::lower($lga->name));
        $stats = ['voters' => 0, 'already' => 0, 'wards_named' => 0, 'wards_added' => 0, 'units_named' => 0, 'units_added' => 0, 'no_phone' => 0, 'bad_phone' => 0, 'skipped' => [], 'skipped_total' => 0];

        @set_time_limit(600);

        DB::transaction(function () use ($rows, $lgas, &$stats) {
            $wards = [];
            $units = [];
            $insert = [];
            $now = now();

            foreach ($rows as $row) {
                $lga = $lgas->get(Str::lower($row['lga']));
                $wardNo = (int) $row['ward_code'];
                $unitNo = (int) $row['pu_code'];
                $problem = match (true) {
                    $lga === null => "Line {$row['line']}: unknown LGA {$row['lga']}",
                    $wardNo < 1 || $row['ward'] === '' => "Line {$row['line']}: no ward",
                    $unitNo < 1 || $row['pu'] === '' => "Line {$row['line']}: no polling unit",
                    $row['name'] === '' => "Line {$row['line']}: no name",
                    default => null,
                };
                if ($problem !== null) {
                    $stats['skipped_total']++;
                    count($stats['skipped']) < 50 && $stats['skipped'][] = $problem;

                    continue;
                }

                $lgaCode = str_pad((string) (int) $row['lga_code'], 2, '0', STR_PAD_LEFT);
                $wardKey = $lga->id.'-'.$wardNo;
                $wards[$wardKey] ??= $this->ward($lga, $lgaCode, $wardNo, $row['ward'], $stats);
                $ward = $wards[$wardKey];
                $units[$wardKey.'-'.$unitNo] ??= $this->unit($ward, $lgaCode, $wardNo, $unitNo, $row['pu'], $stats);
                $unit = $units[$wardKey.'-'.$unitNo];

                $digits = preg_replace('/\D/', '', $row['phone']);
                $phone = $digits === '' ? null : Phone::normalize(strlen($digits) === 10 && in_array($digits[0], ['7', '8', '9'], true) ? '0'.$digits : $digits);
                $digits === '' ? $stats['no_phone']++ : ($phone === null ? $stats['bad_phone']++ : null);

                $insert[] = [
                    'uuid' => Uuid::uuid5(self::NAMESPACE, implode('|', [$unit->inec_code, Str::lower(Str::squish($row['name'])), $phone ?? $digits]))->toString(),
                    'name' => Str::of($row['name'])->squish()->title()->toString(),
                    'phone' => $phone ? Crypt::encryptString($phone) : null,
                    'phone_hash' => $phone ? Phone::hash($phone) : null,
                    'lga_id' => $lga->id,
                    'ward_id' => $ward->id,
                    'polling_unit_id' => $unit->id,
                    'support_level' => null,
                    'notes' => $phone === null && $digits !== '' ? 'Phone in the PU list: '.$row['phone'] : null,
                    'consent_at' => $now,
                    'consent_version' => self::CONSENT_VERSION,
                    'captured_by' => null,
                    'captured_at' => $now,
                    'source' => self::SOURCE,
                    'face_status' => 'not_required',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            foreach (array_chunk($insert, 500) as $chunk) {
                $added = DB::table('voters')->insertOrIgnore($chunk);
                $stats['voters'] += $added;
                $stats['already'] += count($chunk) - $added;
            }

            $this->register->recount();
        });

        // Agents enrolled with these wards' names now land in them.
        $this->matcher->placeWaitingAgents();
        Aggregates::flush();
        Audit::record('voters.pu_canvass', "Imported PU canvass lists: {$stats['voters']} voters, {$stats['wards_named']} wards named, {$stats['wards_added']} added", actor: $by->name, rows: $stats['voters']);

        return $stats;
    }

    /**
     * The register's ward with this INEC number, named from the list; or a new one.
     */
    private function ward(Lga $lga, string $lgaCode, int $number, string $name, array &$stats): Ward
    {
        $code = $lgaCode.'-'.str_pad((string) $number, 2, '0', STR_PAD_LEFT);
        $name = $this->tidy($name);

        $ward = Ward::query()->where('lga_id', $lga->id)->where('inec_code', $code)->first()
            ?? Ward::query()->where('lga_id', $lga->id)->whereNull('inec_code')->get()
                ->first(fn (Ward $ward) => $this->number($ward->register_name ?? $ward->name) === $number);

        if ($ward === null) {
            $label = $lga->name.' Ward '.str_pad((string) $number, 2, '0', STR_PAD_LEFT);
            $stats['wards_added']++;

            return Ward::query()->create([
                'lga_id' => $lga->id, 'name' => $this->freeName($lga->id, $name), 'slug' => $this->freeSlug($lga->id, $name),
                'register_name' => $label, 'code' => '99'.$lgaCode.str_pad((string) $number, 2, '0', STR_PAD_LEFT).'00', 'inec_code' => $code,
            ]);
        }

        if ($ward->name !== $name || $ward->inec_code !== $code) {
            $ward->name !== $name && $stats['wards_named']++;
            $ward->forceFill(['name' => $this->freeName($lga->id, $name, $ward->id), 'inec_code' => $code, 'register_name' => $ward->register_name ?? $ward->name])->save();
        }

        return $ward;
    }

    /**
     * The ward's polling unit with this INEC number, named from the list; or a new one.
     */
    private function unit(Ward $ward, string $lgaCode, int $wardNo, int $number, string $name, array &$stats): PollingUnit
    {
        $code = $ward->inec_code.'-'.str_pad((string) $number, 3, '0', STR_PAD_LEFT);
        $name = $this->tidy($name);

        $unit = PollingUnit::query()->where('ward_id', $ward->id)->where('inec_code', $code)->first()
            ?? PollingUnit::query()->where('ward_id', $ward->id)->whereNull('inec_code')->get()
                ->first(fn (PollingUnit $unit) => (int) substr($unit->code, -3) === $number);

        if ($unit === null) {
            $stats['units_added']++;
            $prefix = $ward->code && strlen($ward->code) === 8 ? $ward->code : '99'.$lgaCode.str_pad((string) $wardNo, 2, '0', STR_PAD_LEFT).'00';

            $register = $prefix.str_pad((string) $number, 3, '0', STR_PAD_LEFT);
            // Never reuse another unit's register code.
            for ($i = 1; PollingUnit::query()->where('code', $register)->exists(); $i++) {
                $register = '98'.substr($lgaCode.str_pad((string) $wardNo, 2, '0', STR_PAD_LEFT).str_pad((string) ($number + $i * 100), 5, '0', STR_PAD_LEFT), 0, 9);
            }

            return PollingUnit::query()->create(['code' => $register, 'name' => $name, 'ward_id' => $ward->id, 'inec_code' => $code]);
        }

        if ($unit->name !== $name || $unit->inec_code !== $code) {
            $unit->name !== $name && $stats['units_named']++;
            $unit->forceFill(['name' => $name, 'inec_code' => $code])->save();
        }

        return $unit;
    }

    /** "Abakaliki Ward 07" → 7. */
    private function number(?string $label): ?int
    {
        return preg_match('/\bWard\s+0*(\d+)\s*$/i', (string) $label, $match) ? (int) $match[1] : null;
    }

    /** ALL CAPS from a spreadsheet → Title Case; mixed case is kept. */
    private function tidy(string $name): string
    {
        $name = Str::squish($name);

        return $name === Str::upper($name) ? Str::title(Str::lower($name)) : $name;
    }

    private function freeName(int $lgaId, string $name, ?int $except = null): string
    {
        $taken = fn (string $candidate) => Ward::query()->where('lga_id', $lgaId)->where('name', $candidate)->when($except, fn ($query) => $query->whereKeyNot($except))->exists();
        $candidate = $name;
        for ($i = 2; $taken($candidate); $i++) {
            $candidate = "{$name} ({$i})";
        }

        return $candidate;
    }

    private function freeSlug(int $lgaId, string $name): string
    {
        $slug = $base = Str::slug($name);
        for ($i = 2; Ward::query()->where('lga_id', $lgaId)->where('slug', $slug)->exists(); $i++) {
            $slug = "{$base}-{$i}";
        }

        return $slug;
    }

    /**
     * @return list<array{line: int, lga: string, lga_code: string, ward: string, ward_code: string, pu: string, pu_code: string, name: string, phone: string}>
     */
    private function read(string $path): array
    {
        $handle = fopen($path, 'r');
        $header = array_map(fn ($value) => Str::snake(trim(str_replace("\u{FEFF}", '', (string) $value))), fgetcsv($handle, escape: '\\') ?: []);
        $columns = ['lga', 'lga_code', 'ward', 'ward_code', 'pu', 'pu_code', 'name', 'phone'];
        if (array_diff($columns, $header) !== []) {
            fclose($handle);
            throw ValidationException::withMessages(['file' => 'The file needs these columns: '.implode(', ', $columns).'.']);
        }

        $rows = [];
        $line = 1;
        while (($values = fgetcsv($handle, escape: '\\')) !== false) {
            $line++;
            if (count(array_filter($values, fn ($value) => trim((string) $value) !== '')) === 0) {
                continue;
            }
            $row = array_combine($header, array_pad(array_slice($values, 0, count($header)), count($header), ''));
            $rows[] = ['line' => $line, ...array_map(fn ($column) => trim((string) $row[$column]), array_combine($columns, $columns))];
            if (count($rows) > self::MAX_ROWS) {
                fclose($handle);
                throw ValidationException::withMessages(['file' => 'Split the file: at most '.number_format(self::MAX_ROWS).' rows at a time.']);
            }
        }
        fclose($handle);

        return $rows;
    }
}
