# SATUSEHAT Dummy Data Pusher

Proyek ini menyediakan solusi komprehensif untuk menghasilkan dan mengirimkan sumber daya FHIR ke SATUSEHAT untuk tujuan pengujian, menggunakan ID yang dikonfigurasi dari Config.json.

## Fitur

- Integrasi API SATUSEHAT dengan akuisisi token OAuth2
- Mekanisme penyegaran token otomatis
- Manajemen tanggal progresif untuk cron job dengan file status (`cron-state.json`)
- Validasi sumber daya FHIR
- Pengisian templat dinamis menggunakan ID dari Config.json
- Logika retry untuk upload yang gagal
- Generasi data berbasis konfigurasi bukan nilai acak
- Suite pengujian komprehensif dengan mode simulasi
- Kemampuan logging dan debugging

## Struktur File

```
dummy-satusehat/
├── Config.json                 # File konfigurasi dengan detail fasilitas dan ID
├── cron-runner.php             # Skrip untuk menjalankan pusher secara periodik dengan tanggal progresif
├── cron-state.json             # File status untuk melacak tanggal terakhir yang diproses oleh cron-runner
├── pusher-workflow.php         # Kelas pusher SATUSEHAT utama
├── test-runner.php             # Runner suite pengujian
├── example.php                 # Contoh skrip penggunaan
└── template/                   # Templat sumber daya FHIR
    ├── AllergyIntolerance.json
    ├── CarePlan.json
    ├── ClinicalImpression.json
    ├── Condition.json
    ├── DiagnosticReport.json
    ├── Encounter.json
    ├── EpisodeOfCare.json
    ├── Immunization.json
    ├── MedicationStatement.json
    ├── Observation.json
    ├── Patient.json
    ├── QuestionnaireResponse.json
    └── ServiceRequest.json
```

## Konfigurasi

Sistem menggunakan file `Config.json` dengan struktur berikut:

```json
{
  "RAM": {
    "ClientId": "your_client_id",
    "ClientSecreet": "your_client_secret",  // Catatan: kesalahan penulisan dari aslinya
    "OrganizationId": "your_organization_id",
    "PatientId": "your_patient_id",
    "PatientName": "Nama Pasien",
    "EncounterId": "your_encounter_id",
    "PractitionerId": "your_practitioner_id",
    "PractitionerName": "Nama Dokter",
    "LocationId": "your_location_id",
    "ObservationId": "your_observation_id",
    "ConditionId": "your_condition_id",
    "SpecimenId": "your_specimen_id",
    "ServiceRequestId": "your_service_request_id",
    "DateCreated": "2024-12-17T08:00:00+07:00",
    "DateCreateText": "Deskripsi kunjungan"
  },
  "SAPTOSARI": {
    "ClientId": "another_client_id",
    "ClientSecreet": "another_client_secret",
    "OrganizationId": "another_organization_id",
    "...": "..."
  }
}
```

## Persiapan

1. Perbarui file `Config.json` dengan kredensial SATUSEHAT Anda dan informasi sumber daya:
   - `ClientId`: ID klien SATUSEHAT Anda
   - `ClientSecreet`: Kunci rahasia SATUSEHAT Anda (catatan: kesalahan penulisan di aslinya)
   - ID sumber daya untuk Pasien, Kunjungan, Tenaga Medis, dll.
   - `PatientName`: Nama untuk pasien (digunakan di bidang tampilan)
   - `PractitionerName`: Nama untuk tenaga medis (digunakan di bidang tampilan)
   - `DateCreated`: Tanggal default untuk sumber daya
   - `DateCreateText`: Deskripsi teks untuk tampilan kunjungan

2. Pastikan direktori logs dapat ditulis:
   ```bash
   mkdir -p logs
   chmod 755 logs
   ```

## Penggunaan

### 1. Kirim sumber daya FHIR tunggal dari template:

```bash
php pusher-workflow.php Patient RAM
```

### 2. Jalankan secara periodik dengan manajemen tanggal progresif (Cron Job):

Gunakan `cron-runner.php` untuk menjalankan pengiriman data secara otomatis dan periodik. Skrip ini mengelola tanggal yang dikirim secara progresif (misalnya, maju 14 hari dari eksekusi terakhir yang berhasil) dan menyimpan status terakhir di `cron-state.json`.

```bash
# Jalankan secara manual (untuk pengujian)
php cron-runner.php

# Contoh setup cron job (akan berjalan setiap hari pada jam 02:00 pagi)
# 0 2 * * * cd /path/to/your/project && php cron-runner.php >> /var/log/satusehat_cron.log 2>&1
```
*Catatan:* Pastikan `cron-state.json` dapat ditulis oleh user yang menjalankan cron job.



## Kelas Utama

### SATUSEHATPusher
Kelas utama yang menangani integrasi API SATUSEHAT dengan:
- Akuisisi dan penyegaran token OAuth2
- Validasi sumber daya FHIR
- Penggantian referensi menggunakan ID yang dikonfigurasi
- Logika retry dengan backoff eksponensial
- Pemrosesan templat dengan nilai berbasis konfigurasi

### Placeholder Templat
Sistem menggunakan placeholder templat yang diganti dengan nilai dari Config.json:
- `{patientID}`, `{patientName}` - ID dan nama pasien
- `{encounterID}`, `{dateCreateText}` - ID dan deskripsi kunjungan
- `{practitionerID}`, `{practitionerName}` - ID dan nama tenaga medis
- `{organizationID}` - ID organisasi
- `{dateCreated}` - Nilai tanggal yang dikonfigurasi
- `{facilityName}` - Nama fasilitas saat ini

### Logger
Menangani logging ke konsol dan file dengan:
- Entri yang diberi stempel waktu
- Pembuatan direktori log otomatis

## Jenis Sumber Daya FHIR yang Didukung

Sistem mendukung jenis sumber daya FHIR berikut:
- Patient
- Encounter
- Condition
- Observation
- DiagnosticReport
- MedicationStatement
- ServiceRequest
- AllergyIntolerance
- CarePlan
- ClinicalImpression
- Immunization
- QuestionnaireResponse
- EpisodeOfCare

## Cara Kerja

1. Sistem membaca ID yang dikonfigurasi dari Config.json untuk setiap fasilitas
2. Saat mengirim sumber daya, itu mengganti semua ID referensi di templat dengan ID yang dikonfigurasi
3. Bidang tanggal diperbarui berdasarkan nilai DateCreated di konfigurasi
4. Sumber daya menjaga konsistensi dengan menggunakan ID yang sama di seluruh sumber daya terkait

## Penanganan Kesalahan

Sistem mencakup penanganan kesalahan komprehensif untuk:
- Kredensial klien yang hilang atau tidak valid
- Token kedaluwarsa (penyegaran otomatis)
- Kesalahan jaringan dengan logika retry
- Pembatasan laju API
- Masalah validasi FHIR

## Logging

Semua operasi dicatat di `logs/satusehat_pusher.log` dengan:
- Stempel waktu
- Detail operasi
- Pesan kesalahan jika ada
- Kode status HTTP dan detail respons

Selain itu, setiap transaksi dicatat dalam file JSON di direktori `logs/transactions/` dengan:
- Data permintaan dan respons untuk setiap sumber daya FHIR yang dikirim
- Nama file berupa `FACILITY_ResourceType_REQUEST_DATE.json` (satu per hari per jenis sumber daya)
- Konten permintaan dan respons JSON lengkap
- Informasi kesalahan jika ada
- Hanya satu file log per kombinasi fasilitas-sumber daya per hari (ditimpa jika dikirim beberapa kali dalam sehari)