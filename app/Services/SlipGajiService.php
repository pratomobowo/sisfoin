<?php

namespace App\Services;

use App\Imports\SlipGajiArrayImport;
use App\Imports\SlipGajiImport;
use App\Models\Dosen;
use App\Models\EmailLog;
use App\Models\Employee;
use App\Models\SlipGajiImportPreview;
use App\Models\SlipGajiDetail;
use App\Models\SlipGajiHeader;
use Barryvdh\DomPDF\Facade\Pdf;
use Exception;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;
use Spatie\Browsershot\Browsershot;

class SlipGajiService
{
    public function uploadAndValidate(UploadedFile $file, string $periode, string $mode = 'standard'): array
    {
        // Check if periode and mode combination already exists
        if (SlipGajiHeader::where('periode', $periode)->where('mode', $mode)->exists()) {
            $modeLabel = $this->getModeLabel($mode);

            return [
                'success' => false,
                'errors' => ['Slip gaji '.$modeLabel.' untuk periode '.$periode.' sudah ada'],
                'warnings' => [],
            ];
        }

        return [
            'success' => true,
            'errors' => [],
            'warnings' => [],
        ];
    }

    public function previewImport(UploadedFile $file, string $periode, int $userId, string $mode = 'standard'): array
    {
        try {
            if (SlipGajiHeader::where('periode', $periode)->where('mode', $mode)->exists()) {
                return [
                    'success' => false,
                    'errors' => ['Slip gaji '.$this->getModeLabel($mode).' untuk periode '.$periode.' sudah ada'],
                ];
            }

            $import = new SlipGajiArrayImport();
            $rows = Excel::toArray($import, $file)[0] ?? [];

            if (empty($rows)) {
                return [
                    'success' => false,
                    'errors' => ['Tidak ada data valid yang berhasil dibaca dari file Excel. Pastikan format file sesuai template.'],
                ];
            }

            $nipCounts = [];
            foreach ($rows as $row) {
                $nip = trim((string) ($row['nip'] ?? ''));
                if ($nip !== '') {
                    $nipCounts[$nip] = ($nipCounts[$nip] ?? 0) + 1;
                }
            }

            DB::beginTransaction();

            $preview = SlipGajiImportPreview::create([
                'token' => Str::random(48),
                'user_id' => $userId,
                'periode' => $periode,
                'mode' => $mode,
                'file_original' => $file->getClientOriginalName(),
                'status' => 'pending',
                'summary_json' => [],
                'row_count' => 0,
                'error_count' => 0,
                'expires_at' => now()->addMinutes(30),
            ]);

            $errorCount = 0;
            $totalNet = 0.0;
            $totalGross = 0.0;
            $totalDeduction = 0.0;

            foreach ($rows as $index => $row) {
                $nip = trim((string) ($row['nip'] ?? ''));
                $errors = [];

                if ($nip === '') {
                    $errors[] = 'NIP wajib diisi';
                } elseif (($nipCounts[$nip] ?? 0) > 1) {
                    $errors[] = 'NIP duplikat dalam file';
                } elseif (! $this->payrollNipExists($nip)) {
                    $errors[] = 'NIP tidak ditemukan di master pegawai/dosen';
                }

                $netAmount = (float) ($row['penerimaan_bersih'] ?? $row['gaji_bersih'] ?? 0);
                $grossAmount = (float) ($row['penerimaan_kotor'] ?? 0);
                $deductionAmount = $this->calculatePreviewDeductions($row);
                $totalNet += $netAmount;
                $totalGross += $grossAmount;
                $totalDeduction += $deductionAmount;

                if (! empty($errors)) {
                    $errorCount++;
                }

                $preview->rows()->create([
                    'row_number' => $index + 2,
                    'nip' => $nip ?: null,
                    'nama' => $this->resolvePayrollName($nip),
                    'net_amount' => $netAmount,
                    'gross_amount' => $grossAmount,
                    'deduction_amount' => $deductionAmount,
                    'data_json' => $row,
                    'validation_status' => empty($errors) ? 'valid' : 'error',
                    'validation_errors_json' => $errors,
                ]);
            }

            $rowCount = count($rows);
            $preview->update([
                'status' => $errorCount > 0 ? 'blocked' : 'ready',
                'row_count' => $rowCount,
                'error_count' => $errorCount,
                'summary_json' => [
                    'row_count' => $rowCount,
                    'valid_count' => $rowCount - $errorCount,
                    'error_count' => $errorCount,
                    'total_net' => $totalNet,
                    'total_gross' => $totalGross,
                    'total_deduction' => $totalDeduction,
                ],
            ]);

            DB::commit();

            return [
                'success' => true,
                'preview_id' => $preview->id,
                'token' => $preview->token,
                'status' => $preview->status,
                'error_count' => $errorCount,
            ];
        } catch (Exception $e) {
            DB::rollBack();
            Log::error('Error creating slip gaji preview: '.$e->getMessage(), ['exception' => $e]);

            return [
                'success' => false,
                'errors' => ['Terjadi kesalahan saat membuat preview import: '.$e->getMessage()],
            ];
        }
    }

    public function commitPreview(string $token, int $userId): array
    {
        $transactionLevel = DB::transactionLevel();

        try {
            $preview = SlipGajiImportPreview::query()
                ->where('token', $token)
                ->where('user_id', $userId)
                ->with('rows')
                ->first();

            if (! $preview) {
                return [
                    'success' => false,
                    'errors' => ['Preview import tidak ditemukan atau bukan milik user ini.'],
                ];
            }

            if ($preview->status !== 'ready' || $preview->error_count > 0) {
                return [
                    'success' => false,
                    'errors' => ['Preview import masih memiliki error. Perbaiki file Excel lalu upload ulang.'],
                ];
            }

            if ($preview->expires_at && $preview->expires_at->isPast()) {
                $preview->update(['status' => 'expired']);

                return [
                    'success' => false,
                    'errors' => ['Preview import sudah kedaluwarsa. Silakan upload ulang.'],
                ];
            }

            if (SlipGajiHeader::where('periode', $preview->periode)->where('mode', $preview->mode)->exists()) {
                return [
                    'success' => false,
                    'errors' => ['Slip gaji '.$this->getModeLabel($preview->mode).' untuk periode '.$preview->periode.' sudah ada'],
                ];
            }

            DB::beginTransaction();

            $header = SlipGajiHeader::create([
                'periode' => $preview->periode,
                'mode' => $preview->mode,
                'file_original' => $preview->file_original,
                'uploaded_by' => $userId,
                'uploaded_at' => now(),
                'status' => SlipGajiHeader::STATUS_DRAFT,
            ]);

            $tableColumns = array_flip(Schema::getColumnListing((new SlipGajiDetail())->getTable()));
            $fillable = array_intersect_key(array_flip((new SlipGajiDetail())->getFillable()), $tableColumns);
            foreach ($preview->rows as $row) {
                $detailData = array_intersect_key($row->data_json ?? [], $fillable);
                $detailData['header_id'] = $header->id;
                $detailData['nip'] = $row->nip;
                $detailData['nama'] = $row->nama ?? '-';
                $detailData['status'] = $detailData['status'] ?: 'KARYAWAN_TETAP';
                $detailData['penerimaan_bersih'] = $detailData['penerimaan_bersih'] ?? $row->net_amount ?? 0;
                SlipGajiDetail::create($detailData);
            }

            $preview->update(['status' => 'committed']);

            DB::commit();

            return [
                'success' => true,
                'header_id' => $header->id,
                'processed_count' => $preview->rows->count(),
            ];
        } catch (Exception $e) {
            while (DB::transactionLevel() > $transactionLevel) {
                DB::rollBack();
            }
            Log::error('Error committing slip gaji preview: '.$e->getMessage(), ['exception' => $e]);

            return [
                'success' => false,
                'errors' => ['Terjadi kesalahan saat menyimpan preview import: '.$e->getMessage()],
            ];
        }
    }

    /**
     * Process and store import directly without preview
     */
    public function processAndStoreImport(UploadedFile $file, string $periode, int $userId, string $mode = 'standard'): array
    {
        $transactionLevel = DB::transactionLevel();

        try {
            // Check if periode and mode combination already exists
            if (SlipGajiHeader::where('periode', $periode)->where('mode', $mode)->exists()) {
                $modeLabel = $this->getModeLabel($mode);

                return [
                    'success' => false,
                    'errors' => ['Slip gaji '.$modeLabel.' untuk periode '.$periode.' sudah ada'],
                ];
            }

            DB::beginTransaction();

            // Create header
            $header = SlipGajiHeader::create([
                'periode' => $periode,
                'mode' => $mode,
                'file_original' => $file->getClientOriginalName(),
                'uploaded_by' => $userId,
                'uploaded_at' => now(),
            ]);

            // Import data using Laravel Excel
            $import = new SlipGajiImport($header->id);
            Excel::import($import, $file);

            $importedCount = SlipGajiDetail::where('header_id', $header->id)->count();
            if ($importedCount === 0) {
                DB::rollBack();

                $rowErrors = method_exists($import, 'getErrors') ? $import->getErrors() : [];
                $errors = ['Tidak ada data valid yang berhasil diimpor. Pastikan kolom NIP terisi dan format file sesuai template terbaru.'];

                if (! empty($rowErrors)) {
                    $errors = array_merge($errors, array_slice($rowErrors, 0, 5));
                }

                return [
                    'success' => false,
                    'errors' => $errors,
                ];
            }

            $duplicateNips = $this->getDuplicateNipsForHeader($header->id);
            if ($duplicateNips->isNotEmpty()) {
                DB::rollBack();

                return [
                    'success' => false,
                    'errors' => ['Terdapat NIP duplikat pada file import: '.$duplicateNips->take(10)->implode(', ')],
                ];
            }

            $unmatchedNips = SlipGajiDetail::query()
                ->from('slip_gaji_detail as s')
                ->leftJoin('employees as e_nip', 'e_nip.nip', '=', 's.nip')
                ->leftJoin('employees as e_nip_pns', 'e_nip_pns.nip_pns', '=', 's.nip')
                ->leftJoin('dosens as d_nip', 'd_nip.nip', '=', 's.nip')
                ->leftJoin('dosens as d_nip_pns', 'd_nip_pns.nip_pns', '=', 's.nip')
                ->where('s.header_id', $header->id)
                ->whereNull('e_nip.id')
                ->whereNull('e_nip_pns.id')
                ->whereNull('d_nip.id')
                ->whereNull('d_nip_pns.id')
                ->distinct()
                ->pluck('s.nip')
                ->filter(fn ($nip) => ! empty($nip))
                ->values();

            $warnings = [];
            if ($unmatchedNips->isNotEmpty()) {
                $sample = $unmatchedNips->take(10)->implode(', ');
                $warnings[] = 'Sebagian data tidak terhubung ke master pegawai/dosen (NIP tidak ditemukan). Jumlah: '.$unmatchedNips->count().'. Contoh NIP: '.$sample;
            }

            DB::commit();

            $response = [
                'success' => true,
                'message' => 'Data slip gaji berhasil diimpor',
                'header_id' => $header->id,
                'processed_count' => $importedCount,
            ];

            if (! empty($warnings)) {
                $response['warnings'] = $warnings;
            }

            return $response;

        } catch (\Exception $e) {
            while (DB::transactionLevel() > $transactionLevel) {
                DB::rollBack();
            }
            Log::error('Error processing and storing import: '.$e->getMessage());

            return [
                'success' => false,
                'errors' => ['Terjadi kesalahan saat memproses file: '.$e->getMessage()],
            ];
        }
    }

    /**
     * Process and update import for existing slip gaji header
     * Upsert pattern: update existing NIP, insert new NIP, delete missing NIP
     */
    public function processAndUpdateImport(SlipGajiHeader $header, UploadedFile $file, int $userId): array
    {
        $transactionLevel = DB::transactionLevel();

        try {
            // Validate header is draft
            if (! $header->isDraft()) {
                return [
                    'success' => false,
                    'errors' => ['Slip gaji harus dalam status draft untuk dapat diupdate. Pindahkan ke draft terlebih dahulu.'],
                ];
            }

            // Read Excel to array
            $import = new SlipGajiArrayImport();
            $rows = Excel::toArray($import, $file);
            $data = $rows[0] ?? [];

            if (empty($data)) {
                return [
                    'success' => false,
                    'errors' => ['Tidak ada data valid yang berhasil dibaca dari file Excel. Pastikan format file sesuai template.'],
                ];
            }

            $duplicateNips = $this->getDuplicateNipsFromRows($data);
            if (! empty($duplicateNips)) {
                return [
                    'success' => false,
                    'errors' => ['Terdapat NIP duplikat pada file update: '.implode(', ', array_slice($duplicateNips, 0, 10))],
                ];
            }

            DB::beginTransaction();

            // Get existing details indexed by NIP
            $existingDetails = SlipGajiDetail::where('header_id', $header->id)
                ->get()
                ->keyBy('nip');

            $excelNips = [];
            $updatedCount = 0;
            $insertedCount = 0;
            $errors = [];

            foreach ($data as $index => $row) {
                $nip = $row['nip'] ?? null;
                if (empty($nip)) {
                    continue;
                }

                $excelNips[] = $nip;

                $detailData = [
                    'status' => $row['status'] ?? null,
                    'gaji_pokok' => $row['gaji_pokok'] ?? 0,
                    'honor_tetap' => $row['honor_tetap'] ?? 0,
                    'tpp' => $row['tpp'] ?? 0,
                    'insentif_golongan' => $row['insentif_golongan'] ?? 0,
                    'tunjangan_keluarga' => $row['tunjangan_keluarga'] ?? 0,
                    'tunjangan_kemahalan' => $row['tunjangan_kemahalan'] ?? 0,
                    'tunjangan_pmb' => $row['tunjangan_pmb'] ?? 0,
                    'tunjangan_golongan' => $row['tunjangan_golongan'] ?? 0,
                    'tunjangan_masa_kerja' => $row['tunjangan_masa_kerja'] ?? 0,
                    'transport' => $row['transport'] ?? 0,
                    'tunjangan_kesehatan' => $row['tunjangan_kesehatan'] ?? 0,
                    'tunjangan_rumah' => $row['tunjangan_rumah'] ?? 0,
                    'tunjangan_pendidikan' => $row['tunjangan_pendidikan'] ?? 0,
                    'tunjangan_struktural' => $row['tunjangan_struktural'] ?? 0,
                    'tunjangan_fungsional' => $row['tunjangan_fungsional'] ?? 0,
                    'beban_manajemen' => $row['beban_manajemen'] ?? 0,
                    'honor_tunai' => $row['honor_tunai'] ?? 0,
                    'penerimaan_kotor' => $row['penerimaan_kotor'] ?? 0,
                    'potongan_arisan' => $row['potongan_arisan'] ?? 0,
                    'potongan_koperasi' => $row['potongan_koperasi'] ?? 0,
                    'potongan_lazmaal' => $row['potongan_lazmaal'] ?? 0,
                    'potongan_bpjs_kesehatan' => $row['potongan_bpjs_kesehatan'] ?? 0,
                    'potongan_bpjs_ketenagakerjaan' => $row['potongan_bpjs_ketenagakerjaan'] ?? 0,
                    'potongan_bkd' => $row['potongan_bkd'] ?? 0,
                    'potongan_lain_lain' => $row['potongan_lain_lain'] ?? 0,
                    'pajak' => $row['pajak'] ?? 0,
                    'pph21_terhutang' => $row['pph21_terhutang'] ?? 0,
                    'pph21_sudah_dipotong' => $row['pph21_sudah_dipotong'] ?? 0,
                    'pph21_kurang_dipotong' => $row['pph21_kurang_dipotong'] ?? 0,
                    'penerimaan_bersih' => $row['penerimaan_bersih'] ?? 0,
                ];

                if ($existingDetails->has($nip)) {
                    // Update existing
                    $existingDetails->get($nip)->update($detailData);
                    $updatedCount++;
                } else {
                    // Insert new
                    $detailData['header_id'] = $header->id;
                    $detailData['nip'] = $nip;
                    SlipGajiDetail::create($detailData);
                    $insertedCount++;
                }
            }

            // Delete NIPs that are not in Excel
            $deletedCount = SlipGajiDetail::where('header_id', $header->id)
                ->whereNotIn('nip', $excelNips)
                ->delete();

            // Update header metadata
            $header->update([
                'file_original' => $file->getClientOriginalName(),
                'uploaded_by' => $userId,
                'uploaded_at' => now(),
            ]);

            DB::commit();

            $warnings = [];
            $importErrors = $import->getErrors();
            if (! empty($importErrors)) {
                $warnings[] = 'Terdapat ' . count($importErrors) . ' baris dengan kesalahan: ' . implode(', ', array_slice($importErrors, 0, 3));
            }

            $message = "Update berhasil: {$updatedCount} data diperbarui, {$insertedCount} data ditambahkan";
            if ($deletedCount > 0) {
                $message .= ", {$deletedCount} data dihapus";
            }

            $response = [
                'success' => true,
                'message' => $message,
                'header_id' => $header->id,
                'updated_count' => $updatedCount,
                'inserted_count' => $insertedCount,
                'deleted_count' => $deletedCount,
            ];

            if (! empty($warnings)) {
                $response['warnings'] = $warnings;
            }

            return $response;

        } catch (\Exception $e) {
            while (DB::transactionLevel() > $transactionLevel) {
                DB::rollBack();
            }
            Log::error('Error processing update import: ' . $e->getMessage());

            return [
                'success' => false,
                'errors' => ['Terjadi kesalahan saat memproses file: ' . $e->getMessage()],
            ];
        }
    }

    private function getModeLabel(string $mode): string
    {
        return match ($mode) {
            'gaji_13' => 'Gaji 13',
            'gaji_14' => 'Gaji 14',
            'thr' => 'THR',
            default => 'Standard',
        };
    }

    private function payrollNipExists(string $nip): bool
    {
        return Employee::query()
            ->where('nip', $nip)
            ->orWhere('nip_pns', $nip)
            ->exists()
            || Dosen::query()
                ->where('nip', $nip)
                ->orWhere('nip_pns', $nip)
                ->exists();
    }

    private function resolvePayrollName(?string $nip): ?string
    {
        if (empty($nip)) {
            return null;
        }

        $employee = Employee::query()
            ->where('nip', $nip)
            ->orWhere('nip_pns', $nip)
            ->first();

        if ($employee) {
            return $employee->nama;
        }

        $dosen = Dosen::query()
            ->where('nip', $nip)
            ->orWhere('nip_pns', $nip)
            ->first();

        return $dosen?->nama;
    }

    private function calculatePreviewDeductions(array $row): float
    {
        $fields = [
            'potongan_arisan',
            'potongan_koperasi',
            'potongan_lazmaal',
            'potongan_bpjs_kesehatan',
            'potongan_bpjs_ketenagakerjaan',
            'potongan_bkd',
            'potongan_lain_lain',
            'pajak',
            'pph21_terhutang',
            'pph21_sudah_dipotong',
            'pph21_kurang_dipotong',
        ];

        return array_reduce($fields, fn (float $total, string $field) => $total + (float) ($row[$field] ?? 0), 0.0);
    }

    private function getDuplicateNipsForHeader(int $headerId)
    {
        return SlipGajiDetail::query()
            ->where('header_id', $headerId)
            ->select('nip', DB::raw('COUNT(*) as total'))
            ->whereNotNull('nip')
            ->groupBy('nip')
            ->having('total', '>', 1)
            ->pluck('nip')
            ->values();
    }

    private function getDuplicateNipsFromRows(array $rows): array
    {
        $counts = [];

        foreach ($rows as $row) {
            $nip = trim((string) ($row['nip'] ?? ''));
            if ($nip === '') {
                continue;
            }

            $counts[$nip] = ($counts[$nip] ?? 0) + 1;
        }

        return array_keys(array_filter($counts, fn (int $count) => $count > 1));
    }

    public function processImport(UploadedFile $file, string $periode, int $uploadedBy, string $mode = 'standard'): array
    {
        DB::beginTransaction();

        try {
            // Store file
            $fileName = 'slip_gaji_'.$periode.'_'.time().'.'.$file->getClientOriginalExtension();
            $filePath = $file->storeAs('slip-gaji', $fileName, 'local');

            // Create header record
            $header = SlipGajiHeader::create([
                'periode' => $periode,
                'mode' => $mode,
                'file_original' => $file->getClientOriginalName(),
                'uploaded_by' => $uploadedBy,
                'uploaded_at' => now(),
            ]);

            // Import data
            $import = new SlipGajiImport($header->id);
            Excel::import($import, $file);

            // Get imported data for preview
            $details = SlipGajiDetail::where('header_id', $header->id)
                ->orderBy('nama')
                ->get();

            DB::commit();

            return [
                'success' => true,
                'header' => $header,
                'details' => $details,
                'total_records' => $details->count(),
                'errors' => [],
                'warnings' => [],
            ];

        } catch (Exception $e) {
            DB::rollBack();

            // Clean up uploaded file if exists
            if (isset($filePath) && Storage::exists($filePath)) {
                Storage::delete($filePath);
            }

            return [
                'success' => false,
                'errors' => ['Gagal memproses file: '.$e->getMessage()],
                'warnings' => [],
            ];
        }
    }

    public function confirmImport(int $headerId): array
    {
        DB::beginTransaction();

        try {
            $header = SlipGajiHeader::findOrFail($headerId);

            // Update all details status to 'confirmed'
            SlipGajiDetail::where('header_id', $headerId)
                ->update(['status' => 'confirmed']);

            DB::commit();

            return [
                'success' => true,
                'message' => 'Data slip gaji berhasil dikonfirmasi',
            ];

        } catch (Exception $e) {
            DB::rollBack();

            return [
                'success' => false,
                'errors' => ['Gagal mengkonfirmasi data: '.$e->getMessage()],
            ];
        }
    }

    public function cancelImport(int $headerId): array
    {
        DB::beginTransaction();

        try {
            $header = SlipGajiHeader::findOrFail($headerId);

            $activeEmailJobs = EmailLog::whereHas('slipGajiDetail', function ($query) use ($headerId) {
                $query->where('header_id', $headerId);
            })->whereIn('status', ['pending', 'processing'])->count();

            if ($activeEmailJobs > 0) {
                DB::rollBack();

                return [
                    'success' => false,
                    'errors' => ['Tidak dapat menghapus slip gaji karena masih ada email pending/processing.'],
                ];
            }

            // Delete all details
            SlipGajiDetail::where('header_id', $headerId)->delete();

            // Delete header
            $header->delete();

            DB::commit();

            return [
                'success' => true,
                'message' => 'Import dibatalkan dan data dihapus',
            ];

        } catch (Exception $e) {
            DB::rollBack();

            return [
                'success' => false,
                'errors' => ['Gagal membatalkan import: '.$e->getMessage()],
            ];
        }
    }

    public function generatePdfSlip(int $detailId): string
    {
        $detail = SlipGajiDetail::with(['header', 'header.uploader', 'employee', 'dosen'])
            ->findOrFail($detailId);

        // Get mode from header
        $mode = $detail->header->mode ?? 'standard';

        // Determine the template based on employee status and mode
        $status = strtolower(str_replace('_', '-', $detail->status));

        // For gaji_13 / gaji_14 mode, use special templates
        if ($mode === 'gaji_13') {
            if ($detail->status === 'KARYAWAN_MAGANG') {
                $template = 'sdm.slip-gaji.pdf-templates.karyawan-kontrak-gaji13';
            } else {
                $template = 'sdm.slip-gaji.pdf-templates.'.$status.'-gaji13';
            }
        } elseif ($mode === 'gaji_14') {
            if ($detail->status === 'KARYAWAN_MAGANG') {
                $template = 'sdm.slip-gaji.pdf-templates.karyawan-kontrak-gaji14';
            } else {
                $template = 'sdm.slip-gaji.pdf-templates.'.$status.'-gaji14';
            }
        } elseif ($mode === 'thr') {
            if ($detail->status === 'KARYAWAN_MAGANG') {
                $template = 'sdm.slip-gaji.pdf-templates.karyawan-kontrak-thr';
            } elseif ($detail->status === 'DOSEN_GURU_BESAR') {
                $template = 'sdm.slip-gaji.pdf-templates.dosen-tetap-thr';
            } elseif ($detail->status === 'DOSEN_PK') {
                throw new \Exception('Dosen PK tidak mendapat slip THR');
            } else {
                $template = 'sdm.slip-gaji.pdf-templates.'.$status.'-thr';
            }
        } else {
            $template = 'sdm.slip-gaji.pdf-templates.'.$status;
        }

        // Fallback to default template if specific template doesn't exist
        if (! \View::exists($template)) {
            $template = 'sdm.slip-gaji.pdf-template';
        }

        // Prepare image data for PDF
        $kopSuratPath = public_path('images/kopsurat.jpg');
        $ttdKusmadiPath = public_path('images/ttd-kusmadi.png');
        $ttdLindaPath = public_path('images/ttd-linda.png');
        $ttdHrdPath = public_path('images/ttd-hrd.png');
        $ttdKaryawanPath = public_path('images/ttd-karyawan.png');

        $kopSuratDataUri = file_exists($kopSuratPath) ? 'data:image/jpeg;base64,'.base64_encode(file_get_contents($kopSuratPath)) : null;
        $ttdKusmadiDataUri = file_exists($ttdKusmadiPath) ? 'data:image/png;base64,'.base64_encode(file_get_contents($ttdKusmadiPath)) : null;
        $ttdLindaDataUri = file_exists($ttdLindaPath) ? 'data:image/png;base64,'.base64_encode(file_get_contents($ttdLindaPath)) : null;
        $ttdHrdDataUri = file_exists($ttdHrdPath) ? 'data:image/png;base64,'.base64_encode(file_get_contents($ttdHrdPath)) : null;
        $ttdKaryawanDataUri = file_exists($ttdKaryawanPath) ? 'data:image/png;base64,'.base64_encode(file_get_contents($ttdKaryawanPath)) : null;

        $data = [
            'detail' => $detail,
            'header' => $detail->header,
            'periode_formatted' => $this->formatPeriode($detail->header->periode),
            'generated_at' => now()->format('d/m/Y H:i:s'),
            'kop_surat_data_uri' => $kopSuratDataUri,
            'ttd_kusmadi_data_uri' => $ttdKusmadiDataUri,
            'ttd_linda_data_uri' => $ttdLindaDataUri,
            'ttd_hrd_data_uri' => $ttdHrdDataUri,
            'ttd_karyawan_data_uri' => $ttdKaryawanDataUri,
        ];

        // Render HTML view
        $html = view($template, $data)->render();

        // Generate PDF using Browsershot
        $browsershot = Browsershot::html($html)
            ->format('A4')
            ->margins(10, 10, 10, 10)
            ->noSandbox()
            ->showBackground()
            ->emulateMedia('print');

        if (env('PUPPETEER_NODE_BINARY')) {
            $browsershot->setNodeBinary(env('PUPPETEER_NODE_BINARY'));
        }

        if (env('PUPPETEER_CHROME_PATH')) {
            $browsershot->setChromePath(env('PUPPETEER_CHROME_PATH'));
        }

        $pdf = $browsershot->pdf();

        return $pdf;
    }

    public function generateBulkPdf(int $headerId): string
    {
        $header = SlipGajiHeader::with(['details.employee', 'details.dosen', 'uploader'])
            ->findOrFail($headerId);

        $data = [
            'header' => $header,
            'details' => $header->details()
                ->leftJoin('employees', 'slip_gaji_detail.nip', '=', 'employees.nip')
                ->leftJoin('dosens', 'slip_gaji_detail.nip', '=', 'dosens.nip')
                ->orderByRaw('COALESCE(employees.nama, dosens.nama, "")')
                ->select('slip_gaji_detail.*')
                ->get(),
            'periode_formatted' => $this->formatPeriode($header->periode),
            'generated_at' => now()->format('d/m/Y H:i:s'),
        ];

        // Render HTML view
        $html = view('sdm.slip-gaji.pdf-bulk', $data)->render();

        // Generate PDF using Browsershot
        $browsershot = Browsershot::html($html)
            ->format('A4')
            ->margins(10, 10, 10, 10)
            ->noSandbox()
            ->showBackground()
            ->emulateMedia('print');

        if (env('PUPPETEER_NODE_BINARY')) {
            $browsershot->setNodeBinary(env('PUPPETEER_NODE_BINARY'));
        }

        if (env('PUPPETEER_CHROME_PATH')) {
            $browsershot->setChromePath(env('PUPPETEER_CHROME_PATH'));
        }

        $pdf = $browsershot->pdf();

        return $pdf;
    }

    public function generatePdfFilename(SlipGajiDetail $detail): string
    {
        // Get employee name
        $nama = $detail->employee ? $detail->employee->nama : ($detail->dosen ? $detail->dosen->nama : 'Unknown');

        // Clean name for filename (remove special characters)
        $namaClean = preg_replace('/[^A-Za-z0-9\-]/', '', str_replace(' ', '-', $nama));

        // Get month from periode (format: YYYY-MM-DD or similar)
        $periode = $detail->header->periode;
        $bulan = date('m', strtotime($periode));

        // Format: bulan-nip-namapegawai.pdf
        return sprintf('%s-%s-%s.pdf', $bulan, $detail->nip, $namaClean);
    }

    public function generateBulkPdfFilename(SlipGajiHeader $header): string
    {
        // Get month from periode
        $periode = $header->periode;
        $bulan = date('m', strtotime($periode));
        $tahun = date('Y', strtotime($periode));

        // Format: slip-gaji-bulan-tahun.pdf
        return sprintf('slip-gaji-%s-%s.pdf', $bulan, $tahun);
    }

    public function getSlipGajiList(array $filters = []): array
    {
        $query = SlipGajiHeader::with('uploader')
            ->withCount('details');

        // Filter by periode
        if (! empty($filters['periode'])) {
            $query->where('periode', 'like', '%'.$filters['periode'].'%');
        }

        // Filter by year
        if (! empty($filters['tahun'])) {
            $query->whereYear('periode', $filters['tahun']);
        }

        $headers = $query->orderBy('periode', 'desc')
            ->paginate(10);

        return [
            'headers' => $headers,
            'filters' => $filters,
        ];
    }

    public function getSlipGajiDetails(int $headerId, array $filters = []): array
    {
        $header = SlipGajiHeader::with('uploader')->findOrFail($headerId);

        $query = SlipGajiDetail::with(['employee', 'dosen', 'employeeByNipPns', 'dosenByNipPns'])->where('header_id', $headerId);

        // Filter by search (NIP or nama from relations)
        if (! empty($filters['search'])) {
            $query->where(function ($q) use ($filters) {
                $q->where('slip_gaji_detail.nip', 'like', '%'.$filters['search'].'%')
                    ->orWhereHas('employee', function ($subQ) use ($filters) {
                        $subQ->where('nama', 'like', '%'.$filters['search'].'%')
                            ->orWhere('gelar_depan', 'like', '%'.$filters['search'].'%')
                            ->orWhere('gelar_belakang', 'like', '%'.$filters['search'].'%');
                    })
                    ->orWhereHas('employeeByNipPns', function ($subQ) use ($filters) {
                        $subQ->where('nama', 'like', '%'.$filters['search'].'%')
                            ->orWhere('gelar_depan', 'like', '%'.$filters['search'].'%')
                            ->orWhere('gelar_belakang', 'like', '%'.$filters['search'].'%');
                    })
                    ->orWhereHas('dosen', function ($subQ) use ($filters) {
                        $subQ->where('nama', 'like', '%'.$filters['search'].'%')
                            ->orWhere('gelar_depan', 'like', '%'.$filters['search'].'%')
                            ->orWhere('gelar_belakang', 'like', '%'.$filters['search'].'%');
                    })
                    ->orWhereHas('dosenByNipPns', function ($subQ) use ($filters) {
                        $subQ->where('nama', 'like', '%'.$filters['search'].'%')
                            ->orWhere('gelar_depan', 'like', '%'.$filters['search'].'%')
                            ->orWhere('gelar_belakang', 'like', '%'.$filters['search'].'%');
                    });
            });
        }

        // Filter by NIP
        if (! empty($filters['nip'])) {
            $query->where('nip', 'like', '%'.$filters['nip'].'%');
        }

        // Filter by nama (search in relations)
        if (! empty($filters['nama'])) {
            $query->where(function ($q) use ($filters) {
                $q->whereHas('employee', function ($subQ) use ($filters) {
                    $subQ->where('nama', 'like', '%'.$filters['nama'].'%')
                        ->orWhere('gelar_depan', 'like', '%'.$filters['nama'].'%')
                        ->orWhere('gelar_belakang', 'like', '%'.$filters['nama'].'%');
                })
                    ->orWhereHas('employeeByNipPns', function ($subQ) use ($filters) {
                        $subQ->where('nama', 'like', '%'.$filters['nama'].'%')
                            ->orWhere('gelar_depan', 'like', '%'.$filters['nama'].'%')
                            ->orWhere('gelar_belakang', 'like', '%'.$filters['nama'].'%');
                    })
                    ->orWhereHas('dosen', function ($subQ) use ($filters) {
                        $subQ->where('nama', 'like', '%'.$filters['nama'].'%')
                            ->orWhere('gelar_depan', 'like', '%'.$filters['nama'].'%')
                            ->orWhere('gelar_belakang', 'like', '%'.$filters['nama'].'%');
                    })
                    ->orWhereHas('dosenByNipPns', function ($subQ) use ($filters) {
                        $subQ->where('nama', 'like', '%'.$filters['nama'].'%')
                            ->orWhere('gelar_depan', 'like', '%'.$filters['nama'].'%')
                            ->orWhere('gelar_belakang', 'like', '%'.$filters['nama'].'%');
                    });
            });
        }

        // Filter by status (aktif/tidak_aktif)
        if (! empty($filters['status'])) {
            if ($filters['status'] === 'aktif') {
                $query->where(function ($q) {
                    $q->whereHas('employee', function ($subQ) {
                        $subQ->where('status_aktif', true);
                    })
                        ->orWhereHas('employeeByNipPns', function ($subQ) {
                            $subQ->where('status_aktif', true);
                        })
                        ->orWhereHas('dosen', function ($subQ) {
                            $subQ->where('status_aktif', true);
                        })
                        ->orWhereHas('dosenByNipPns', function ($subQ) {
                            $subQ->where('status_aktif', true);
                        });
                });
            } elseif ($filters['status'] === 'tidak_aktif') {
                $query->where(function ($q) {
                    $q->whereHas('employee', function ($subQ) {
                        $subQ->where('status_aktif', false);
                    })
                        ->orWhereHas('employeeByNipPns', function ($subQ) {
                            $subQ->where('status_aktif', false);
                        })
                        ->orWhereHas('dosen', function ($subQ) {
                            $subQ->where('status_aktif', false);
                        })
                        ->orWhereHas('dosenByNipPns', function ($subQ) {
                            $subQ->where('status_aktif', false);
                        });
                });
            }
        }

        // Filter by no email (employees without email)
        if (! empty($filters['filterNoEmail']) && $filters['filterNoEmail']) {
            $query->where(function ($q) {
                $q->whereHas('employee', function ($subQ) {
                    $subQ->where(function ($subSubQ) {
                        $subSubQ->whereNull('email_kampus')
                            ->whereNull('email');
                    });
                })
                    ->orWhereHas('employeeByNipPns', function ($subQ) {
                        $subQ->where(function ($subSubQ) {
                            $subSubQ->whereNull('email_kampus')
                                ->whereNull('email');
                        });
                    })
                    ->orWhereHas('dosen', function ($subQ) {
                        $subQ->where(function ($subSubQ) {
                            $subSubQ->whereNull('email_kampus')
                                ->whereNull('email');
                        });
                    })
                    ->orWhereHas('dosenByNipPns', function ($subQ) {
                        $subQ->where(function ($subSubQ) {
                            $subSubQ->whereNull('email_kampus')
                                ->whereNull('email');
                        });
                    })
                    ->orWhere(function ($q) {
                        $q->whereDoesntHave('employee')
                            ->whereDoesntHave('employeeByNipPns')
                            ->whereDoesntHave('dosen')
                            ->whereDoesntHave('dosenByNipPns');
                    });
            });
        }

        // Apply sorting
        $sortBy = $filters['sort'] ?? 'nama';
        switch ($sortBy) {
            case 'nip':
                $query->orderBy('nip');
                break;
            case 'penerimaan_bersih_desc':
                $query->orderBy('penerimaan_bersih', 'desc');
                break;
            case 'penerimaan_bersih_asc':
                $query->orderBy('penerimaan_bersih', 'asc');
                break;
            case 'potongan_desc':
                $query->orderByRaw('(COALESCE(potongan_arisan, 0) + COALESCE(potongan_koperasi, 0) + COALESCE(potongan_lazmaal, 0) + COALESCE(potongan_bpjs_kesehatan, 0) + COALESCE(potongan_bpjs_ketenagakerjaan, 0) + COALESCE(potongan_bkd, 0) + COALESCE(potongan_lain_lain, 0) + COALESCE(pph21_terhutang, 0) + COALESCE(pph21_sudah_dipotong, 0) + COALESCE(pph21_kurang_dipotong, 0) + COALESCE(pajak, 0)) DESC');
                break;
            case 'potongan_asc':
                $query->orderByRaw('(COALESCE(potongan_arisan, 0) + COALESCE(potongan_koperasi, 0) + COALESCE(potongan_lazmaal, 0) + COALESCE(potongan_bpjs_kesehatan, 0) + COALESCE(potongan_bpjs_ketenagakerjaan, 0) + COALESCE(potongan_bkd, 0) + COALESCE(potongan_lain_lain, 0) + COALESCE(pph21_terhutang, 0) + COALESCE(pph21_sudah_dipotong, 0) + COALESCE(pph21_kurang_dipotong, 0) + COALESCE(pajak, 0)) ASC');
                break;
            default:
                // Join deduplicated name sources by NIP to avoid duplicate rows when
                // employees/dosens tables contain repeated records for the same NIP.
                $employeeNameSubquery = DB::table('employees as e')
                    ->selectRaw('e.nip, MAX(TRIM(CONCAT(COALESCE(e.gelar_depan, ""), " ", COALESCE(e.nama, ""), CASE WHEN e.gelar_belakang IS NOT NULL AND e.gelar_belakang != "" THEN CONCAT(", ", e.gelar_belakang) ELSE "" END))) as full_name')
                    ->whereNotNull('e.nip')
                    ->groupBy('e.nip');

                $dosenNameSubquery = DB::table('dosens as d')
                    ->selectRaw('d.nip, MAX(TRIM(CONCAT(COALESCE(d.gelar_depan, ""), " ", COALESCE(d.nama, ""), CASE WHEN d.gelar_belakang IS NOT NULL AND d.gelar_belakang != "" THEN CONCAT(", ", d.gelar_belakang) ELSE "" END))) as full_name')
                    ->whereNotNull('d.nip')
                    ->groupBy('d.nip');

                $query
                    ->leftJoinSub($employeeNameSubquery, 'sg_emp', function ($join) {
                        $join->on('sg_emp.nip', '=', 'slip_gaji_detail.nip');
                    })
                    ->leftJoinSub($dosenNameSubquery, 'sg_dsn', function ($join) {
                        $join->on('sg_dsn.nip', '=', 'slip_gaji_detail.nip');
                    })
                    ->orderByRaw('COALESCE(
                        NULLIF(sg_emp.full_name, ""),
                        NULLIF(sg_dsn.full_name, ""),
                        ""
                    ) ASC')
                    ->select('slip_gaji_detail.*');
                break;
        }

        // Get perPage from filters, default to 20
        $perPage = $filters['perPage'] ?? 20;
        $details = $query->paginate($perPage);

        return [
            'header' => $header,
            'details' => $details,
            'filters' => $filters,
        ];
    }

    public function getSlipGajiDetailById(int $detailId): ?SlipGajiDetail
    {
        return SlipGajiDetail::with(['employee', 'dosen', 'employeeByNipPns', 'dosenByNipPns'])->find($detailId);
    }

    private function formatPeriode(string $periode): string
    {
        $months = [
            '01' => 'Januari', '02' => 'Februari', '03' => 'Maret',
            '04' => 'April', '05' => 'Mei', '06' => 'Juni',
            '07' => 'Juli', '08' => 'Agustus', '09' => 'September',
            '10' => 'Oktober', '11' => 'November', '12' => 'Desember',
        ];

        [$year, $month] = explode('-', $periode);

        return $months[$month].' '.$year;
    }
}
