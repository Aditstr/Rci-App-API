# PostgreSQL Concurrency Harness (R2.7)

Harness mandiri untuk menguji empat jalur konsultasi RCI terhadap PostgreSQL
staging (`rci_staging`) memakai **dua proses PHP OS** dan koneksi database
independen. Bukan PHPUnit, bukan SQLite, bukan `RefreshDatabase`.

## Batas keselamatan

- Guard menolak proses kecuali `APP_ENV=staging`, `RCI_CONCURRENCY_ALLOW=1`,
  driver `pgsql`, database `rci_staging`, username `rci_staging_user`.
- Configuration cache ditolak (`bootstrap/cache/config.php`).
- Fixture dicatat per ID di `manifests/<run_id>/manifest.json`.
- Cleanup hanya menghapus ID tersebut, urut foreign key. Tidak ada `TRUNCATE`,
  `DELETE` massal, `migrate:fresh`, `db:wipe`, atau `db:seed`.
- Tidak ada perubahan pada kode produksi, migration, `phpunit.xml`, atau `.env`.

## Prasyarat

- PHP 8.3 dengan ekstensi `pdo_pgsql`.
- Dependency Composer terpasang (termasuk `mockery/mockery`, dipakai
  `Sanctum::actingAs`).
- 38 migration sudah berjalan di `rci_staging`.
- Tidak ada `php artisan config:cache` yang aktif.

## Environment (PowerShell)

```powershell
$env:APP_ENV='staging'
$env:RCI_CONCURRENCY_ALLOW='1'
$env:DB_CONNECTION='pgsql'
$env:DB_HOST='<host-staging>'
$env:DB_PORT='5432'
$env:DB_DATABASE='rci_staging'
$env:DB_USERNAME='rci_staging_user'
$env:DB_PASSWORD=(Read-Host -AsSecureString | ConvertFrom-SecureString -AsPlainText)
$env:CACHE_STORE='array'
$env:LOG_CHANNEL='stderr'
```

Jangan menulis password ke file, manifest, atau argumen CLI. Harness tidak
pernah mencetak `DB_PASSWORD`.

## Preflight (read-only)

```powershell
php tests/Concurrency/preflight.php
```

Memeriksa koneksi, tabel, kolom, tipe `cases.public_ref` (uuid), unique index
`active_case_id` dan `public_ref`, advisory lock, serta akses
`pg_stat_activity`/`pg_blocking_pids`. Tidak membuat baris.

## Menjalankan skenario

Satu kali, urutan worker A lebih dulu:

```powershell
php tests/Concurrency/coordinator.php --scenario=accept_race --order=ab
```

Urutan dibalik (B lebih dulu), lalu mode balapan murni:

```powershell
php tests/Concurrency/coordinator.php --scenario=accept_race --order=ba
php tests/Concurrency/coordinator.php --scenario=accept_race --order=simultaneous
```

Empat skenario:

```powershell
php tests/Concurrency/coordinator.php --scenario=accept_race
php tests/Concurrency/coordinator.php --scenario=release_vs_message
php tests/Concurrency/coordinator.php --scenario=cancel_vs_message
php tests/Concurrency/coordinator.php --scenario=message_vs_complete
```

Opsi lain:

- `--iterations=10` menjalankan skenario berulang dengan `run_id` baru.
- `--timeout=30` batas detik untuk readiness dan penantian lock.
- `--keep` tidak menghapus fixture (untuk investigasi).
- `--manifest-dir=<path>` mengganti lokasi artefak run.

Untuk cakupan dua urutan, jalankan `--order=ab` dan `--order=ba` untuk setiap
skenario. `--order=simultaneous` dipakai untuk melihat race murni berulang.

## Cara kerja sinkronisasi

1. Coordinator membuat fixture, lalu mengambil **row lock** pada baris `cases`.
2. Coordinator memegang **advisory lock** per worker sebelum worker dijalankan.
3. Worker bootstrap Laravel sendiri, menulis ready file, lalu menunggu
   advisory lock.
4. Coordinator melepas advisory lock satu per satu (`ab`/`ba`) sehingga urutan
   masuk ke row lock dapat dikendalikan, atau melepas keduanya sekaligus
   (`simultaneous`).
5. Coordinator memantau `pg_stat_activity` (snapshot disegarkan dengan
   `pg_stat_clear_snapshot()` setiap poll) sampai **kedua** worker terbukti
   menunggu row lock pada tabel `cases`: identitas `db_pid` (dan
   `application_name`) cocok dengan ready file, `state = active`,
   `wait_event_type = Lock`, dan query yang menunggu adalah statement locking
   (`FOR UPDATE`/`FOR SHARE`) yang menyentuh `cases`. Blocker tidak harus
   coordinator secara langsung: rantai `pg_blocking_pids()` boleh melewati
   worker lain pada run yang sama (lihat "Blocker chain"). Wait pada tabel lain
   (mis. `users`), advisory lock, dan query non-locking **tidak** dihitung
   sebagai bukti. Kedua bukti harus terlihat pada poll yang sama, bukan pada
   dua waktu berbeda.
6. Baru setelah itu row lock dilepas. Jika dua penunggu tidak terdeteksi,
   hasilnya `INCONCLUSIVE`, bukan `PASS`. Kegagalan cek pertama tidak
   menghentikan spawn worker kedua; keduanya tetap diperiksa di gate final.
   Saat gate gagal, `dumpActivity()` menyimpan snapshot mentah
   `pg_stat_activity` sebelum row lock dilepas atau worker dihentikan, dan
   `discarded_evidence` menyimpan setiap wait yang ditolak beserta alasannya.
7. Worker memakai `Sanctum::actingAs()` lalu mengirim request lewat
   `Illuminate\Contracts\Http\Kernel` (`Request::create()` + `handle()` +
   `terminate()`), sehingga middleware, Gate, controller, dan service asli
   ikut berjalan.

## Bukti row lock, transactionid, dan advisory lock

Ketiganya muncul sebagai `wait_event_type = Lock`, tetapi artinya berbeda dan
hanya satu yang boleh dipakai sebagai bukti gate.

| Bentuk wait | Arti | Diterima? |
|---|---|---|
| `wait_event = tuple`/`transactionid`, query `... FROM "cases" ... FOR UPDATE` | worker antre pada baris `cases` yang dikunci coordinator, atau di belakang worker lain yang antre pada baris itu | ya |
| `wait_event = transactionid`, query `SELECT ... FROM "users" ...` | menunggu transaksi lain selesai untuk tuple di `users`; bukan row lock `cases` | tidak |
| `wait_event = advisory` / query `pg_advisory_*` | sinkronisasi advisory gate | tidak |
| `wait_event = transactionid`, query FK `... FOR KEY SHARE` pada tabel lain | FK check, bukan row lock `cases` | tidak |

`transactionid` **tidak** otomatis ditolak: jika query yang menunggu adalah
statement `FOR UPDATE`/`FOR SHARE` terhadap `cases` dan rantai blocker-nya
sampai ke PID coordinator, wait itu tetap sah. Yang ditolak adalah lock pada
tabel lain. `wait_event` boleh berbeda antar worker: PostgreSQL 18 melaporkan
penunggu pertama sebagai `transactionid` (menunggu XID pemegang row lock) dan
penunggu berikutnya sebagai `tuple` (menunggu tuple yang sama). Keduanya sah,
syaratnya sama-sama `wait_event_type = Lock`.

Kriteria PASS untuk satu worker (semua harus benar, pada poll yang sama):

1. `db_pid` sama dengan ready file.
2. `application_name` sama dengan identitas run aktif.
3. `state = active`.
4. `wait_event_type = Lock`.
5. `pg_blocking_pids(pid)` punya rantai ke PID coordinator.
6. Bukan advisory lock.
7. Query menyentuh tabel `cases` (toleran terhadap `cases`, `"cases"`,
   `public.cases`, `"public"."cases"`).
8. Query memakai `FOR UPDATE`, `FOR NO KEY UPDATE`, `FOR SHARE`, atau
   `FOR KEY SHARE`.
9. `pg_locks` pada poll yang sama menunjukkan lock target berada di baris
   `cases` yang sama (lihat "Membaca `coordinator_xid` dan `pg_locks`").

### Blocker chain

Poin 5 tidak berarti `pg_blocking_pids(worker)` harus memuat PID coordinator.
PostgreSQL mengantrekan penunggu pada pemegang lock, bukan pada pemilik akhir
baris. Contoh nyata (run `conc-20261213-054145-04a4f882`):

| Sesi | PID | `wait_event` | `pg_blocking_pids` |
|---|---|---|---|
| Worker B | 11204 | `tuple` | `{5692}` |
| Worker A | 5692 | `transactionid` | `{15280}` |
| Coordinator | 15280 | — | — |

Chain B → A → coordinator. Worker B sah walau coordinator tidak muncul di
`pg_blocking_pids(11204)`.

`resolveBlockerPath()` menelusuri `pg_blocking_pids()` secara breadth-first
dari PID worker:

- Hanya PID worker run ini (`db_pid` dari ready file) yang boleh menjadi hop
  antara; PID di luar run ditolak, kecuali coordinator sebagai root.
- PID yang sudah dikunjungi tidak dimasuki lagi, jadi chain siklik tidak bisa
  lolos.
- Jalur yang diterima harus berakhir tepat di PID coordinator. Hasilnya
  disimpan sebagai `blocker_path`, mis. `[11204, 5692, 15280]`.
- Chain yang langsung ke coordinator (`[5692, 15280]`) tetap sah. Ini
  disengaja: pada `--order=ba` atau `--order=simultaneous` urutan antre bisa
  terbalik atau kedua worker menunggu langsung ke coordinator, dan menuntut
  arah B → A secara literal akan menolak bukti yang benar.

`blocker_path` disimpan per worker di `evidence` (`overlap.evidence.<role>`),
bersama `direct_blockers` (isi mentah `pg_blocking_pids`), `root_coordinator_pid`,
`lock_target`, dan `pg_locks` mentah di `overlap.pg_locks`.

### Snapshot statistik

`pg_stat_activity` tidak selalu live. Di dalam satu transaksi, PostgreSQL
menyalin backend-status (termasuk `state`, `query`, dan daftar sesi) ke memori
lokal pada pembacaan pertama, lalu memakai salinan itu sampai transaksi
selesai. Hanya `wait_event` dan `pg_blocking_pids()` yang tetap live. Karena
coordinator menahan `BEGIN` + row lock sepanjang run, tanpa penyegaran worker
yang connect setelah pembacaan pertama tidak akan muncul, dan `state`/`query`
bisa tertinggal pada statement lama (mis. `DEALLOCATE pdo_stmt_...`).

Karena itu `activityRowsFor()` dan `dumpActivity()` memanggil
`select pg_stat_clear_snapshot()` sebelum **setiap** pembacaan, bukan sekali di
awal. Fungsi ini hanya membuang cache lokal backend coordinator (tanpa lock,
WAL, atau commit), sehingga transaksi dan row lock tetap ditahan.
`waitDurations()` ikut memakai snapshot segar karena membaca lewat
`activityRowsFor()`. Syarat `state = active` baru bermakna setelah snapshot
disegarkan: state dan query berasal dari salinan yang sama, jadi query lama
milik backend idle tidak bisa lolos sebagai query aktif.

PASS overlap hanya jika, pada poll yang sama: kedua worker memenuhi semua
kriteria di atas, masing-masing punya blocker path ke coordinator, dan
`pg_locks` membuktikan keduanya menunggu **baris `cases` yang sama**. Dua query
yang kebetulan mirip tidak cukup. `diagnostics.case_target` juga harus
menunjukkan kedua worker di-spawn untuk `case_id`/`public_ref` manifest yang
sama (`same_case = true`); kalau tidak, overlap ditolak sebagai
`INCONCLUSIVE`. Satu worker saja, wait pada tabel lain, atau lock target
berbeda berarti `INCONCLUSIVE`.

### Membaca `discarded_evidence`

`discarded_evidence` ada di `result.json` (`overlap` dan `diagnostics`) dan
berisi setiap wait milik run ini yang ditolak, dengan field `db_pid`,
`application_name`, `wait_event_type`, `wait_event`, `backend_xid`,
`xact_start`, `query_start`, `state_change`, `blockers`, `blocker_path`,
`lock_target`, `lock_classification`, `query`, `role`, `occurrences`, dan
`rejected_reason`.
`occurrences` menghitung berapa kali wait yang sama terlihat selama polling.
Contoh `rejected_reason`:

- `state bukan active`
- `query bukan locking query (FOR UPDATE/FOR SHARE)`
- `query bukan terhadap tabel cases`
- `wait_event_type bukan Lock`
- `blocker chain tidak mencapai coordinator lewat worker run ini`
- `tuple lock menunjuk baris cases yang berbeda`
- `identitas lock target tidak terlihat di pg_locks`
- `transactionid yang ditunggu bukan milik blocker langsung`
- `advisory lock, bukan row lock cases`
- `pid/application_name tidak cocok dengan worker dan run aktif`

Entri di sini **tidak** boleh dibaca sebagai bukti concurrency, walau
`blockers`-nya menunjuk proses run ini. Adanya entri berarti gate menolak wait
tersebut secara sadar, bukan kehilangan data. Field `blocker_path` dan
`lock_target` pada entri yang ditolak hanya konteks diagnostik.

### Membaca `process_status`

`process_status` (top-level `result.json`, diambil tepat sebelum worker
dihentikan) memuat per worker: `pid`, `db_pid`, `ready_at`,
`application_name`, `captured_at`, `running`, `exitcode`, `signaled`,
`termsig`, `stopped`, `last_phase`, `seen_in_pg_stat_activity`, dan
`diagnostic`.

- `running = true` + `seen_in_pg_stat_activity = false` → proses hidup tetapi
  tidak punya sesi database. `diagnostic` menandainya sebagai kemungkinan hang
  di luar database; itu petunjuk, bukan fakta.
- `running = false` + `exitcode`/`termsig` → proses sudah berhenti; kombinasikan
  dengan `last_phase` untuk melihat langkah terakhirnya.
- `last_phase` hanya breadcrumb terakhir yang sempat ditulis worker
  (`request_start` berarti request sudah dikirim, bukan berarti sudah menyentuh
  database).

### Membaca `coordinator_xid` dan `pg_locks`

`diagnostics.coordinator_xid` adalah XID transaksi coordinator yang memegang
row lock, direkam setelah `BEGIN` + `SELECT ... FOR UPDATE cases`. Nilainya
`null` bila PostgreSQL belum memberikannya; tidak ada bukti yang dibuat-buat.
`diagnostics.pg_locks.after_first_wait` dan `diagnostics.pg_locks.final_gate`
berisi baris `pg_locks` untuk PID coordinator dan PID worker: `locktype`,
`mode`, `granted`, `transactionid`, `relation_oid`, `relation_name`,
`relation_schema`, `page`, dan `tuple`.

`verifyLockTargets()` memakai snapshot `pg_locks` dari poll yang sama dengan
bukti `pg_stat_activity`, dengan dua jalur:

1. **Tuple lock terlihat (utama).** Semua tuple lock pada `cases` untuk PID
   run ini harus menunjuk satu `(relation_oid, page, tuple)`. Contoh run
   `conc-20261213-054145-04a4f882`: Worker A memegang tuple `cases` page 0
   tuple 4 `granted = true`, Worker B menunggu tuple yang sama
   `granted = false`. Identifier lock disimpan di `lock_target` dan
   `overlap.lock_target` (`<oid>:<page>:<tuple>`). Lebih dari satu baris
   berbeda → ditolak.
2. **Tuple lock tidak terlihat (fallback).** Jika PostgreSQL tidak
   menampilkan tuple lock pada `cases`, dipakai kepemilikan XID: XID yang
   ditunggu worker (`locktype = transactionid`, `granted = false`) harus sama
   dengan `backend_xid` blocker langsungnya dari `blocker_path`, atau dengan
   XID coordinator (dari lock `transactionid` `granted = true` milik
   coordinator, fallback `coordinator_xid`). Contoh: Worker A menunggu
   `transactionid = 5816` dan coordinator memegang `ExclusiveLock` pada
   `transactionid = 5816`.

Aturan semantik yang dipakai:

- Relation divalidasi lewat **OID** (`pg_locks.relation` → `pg_class.oid`,
  `pg_namespace.nspname`) dan harus `public.cases`. Nama index atau nama
  `regclass` tidak dipakai.
- Coordinator **tidak** wajib punya tuple lock `granted = true`. Row lock
  normalnya tersimpan pada tuple di disk dan sering tidak tampil di
  `pg_locks`; ketiadaannya bukan alasan menolak bukti.
- `pg_blocking_pids()` tetap sumber utama hubungan blocker; `pg_locks` hanya
  menguatkan bahwa lock target adalah baris `cases` yang sama.
- Tuple lock pada tabel lain diabaikan untuk penentuan target, karena query
  yang dinilai sudah dipastikan locking pada `cases`.
- `locktype = advisory` bukan row lock `cases`.
- `transactionid` saja bukan bukti; harus disertai rantai blocker ke
  coordinator dan query locking pada `cases`.

## Hasil

Setiap run menulis ke `tests/Concurrency/manifests/<run_id>/`:

- `manifest.json` — semua ID fixture (tanpa password/token).
- `worker-a.result.json`, `worker-b.result.json` — respons HTTP, durasi, error.
- `worker-a.phase.log`, `worker-b.phase.log` — breadcrumb append-only:
  `bootstrap`, `guard`, `database_connection`, `application_name_set`, `ready`,
  `advisory_wait`, `advisory_acquired`, `request_start`, `request_complete`,
  `result_written`, `shutdown`. Baris terakhir tetap ada walau worker dibunuh.
- `worker-a.stdout.log`, `worker-a.stderr.log`, dan padanan B.
- `result.json` — verdict, bukti overlap (`evidence` dengan `direct_blockers`,
  `blocker_path`, `root_coordinator_pid`, `lock_target`), `pg_locks` mentah,
  `discarded_evidence`, durasi menunggu, snapshot DB, `process_status`,
  `diagnostics` (termasuk `fixture_transaction`, `coordinator_xid`,
  `case_target`, dan `pg_locks`), cleanup, dan `activity` mentah saat gate
  gagal. Jika `json_encode` gagal, file tetap ditulis dengan `json_error` dan
  diagnosis exception, bukan `{}`.

Status:

- `PASS` — kedua worker terbukti antre pada baris `cases` yang sama (blocker
  chain ke coordinator + lock target terverifikasi) **dan** seluruh assertion
  state database terpenuhi. Overlap saja bukan PASS: `accept_race` tetap harus
  menghasilkan tepat satu `200`, satu `409 ASSIGNMENT_CONFLICT`, satu
  assignment active, satu honorarium, dan satu audit `consultation.assigned`.
- `FAIL` — overlap row lock `cases` terbukti tetapi respons atau state database
  melanggar aturan lifecycle.
- `INCONCLUSIVE` — overlap tidak terbukti (termasuk wait pada tabel lain,
  blocker chain yang tidak sampai ke coordinator, lock target berbeda, atau
  `case_target.same_case = false`), worker gagal bootstrap, atau respons tidak
  lengkap. Jangan dibaca sebagai PASS.
- Error harness (`exit code 3`) — fixture meninggalkan transaksi terbuka
  (`fixture_transaction.transaction_level != 0`), guard menolak, atau fixture
  tidak lengkap. Tidak ada klaim concurrency yang dibuat.

Exit code coordinator: `0` PASS, `1` FAIL, `2` INCONCLUSIVE, `3` error harness.

## Cleanup

Normalnya cleanup berjalan otomatis di blok `finally`, termasuk saat gagal.
Keberhasilan dinilai dari tidak ada ID manifest yang tersisa dan tidak ada
kegagalan query DELETE, bukan dari `deleted === expected`. Cleanup kedua pada
manifest yang sudah bersih tetap `ok`. Untuk run `--keep` atau coordinator
yang mati di tengah jalan:

```powershell
php tests/Concurrency/cleanup.php --manifest=tests/Concurrency/manifests/<run_id>/manifest.json
```

Urutan hapus: `compliance_flags`, `audit_events`, `chat_messages`,
`consultation_honoraria`, `consultation_assignments`, `cases`,
`subscriptions`, `expert_profiles`, `personal_access_tokens`, `users`.

## Ekspektasi per skenario

| Skenario | Hasil sah |
|---|---|
| `accept_race` | satu `200`, satu `409 ASSIGNMENT_CONFLICT`; 1 assignment active, 1 honorarium `pending_amount`, 1 audit `consultation.assigned` |
| `release_vs_message` | release `200` + chat `403` (case `queued`, assignment `released`, honorarium `void`, 0 pesan) **atau** chat `201` + release `409 RELEASE_NOT_ALLOWED` (case `in_progress`, assignment active, 1 pesan) |
| `cancel_vs_message` | cancel `200` + chat `403` (case `cancelled`, assignment `released`, honorarium `void`) **atau** chat `201` + cancel `409 CANCELLATION_NOT_ALLOWED` (case `in_progress`, 1 pesan) |
| `message_vs_complete` | complete `200` + chat `403` (0 pesan) **atau** chat `201` + complete `200` (1 pesan); final case `completed`, assignment `completed`, `active_case_id` null, 1 audit `consultation.completed` |

## Risiko yang belum dibuktikan

- Hanya isolasi default `READ COMMITTED`; `REPEATABLE READ`/`SERIALIZABLE` tidak diuji.
- Guard unique `active_case_id` kemungkinan tidak pernah terpicu karena row lock
  sudah menserialkan `accept`.
- Urutan pemenang pada row lock tidak dijamin PostgreSQL; `--order` hanya
  membuat urutan kedatangan lebih mungkin, bukan pasti.
- Hanya dua sesi. Lock timeout, antrean panjang, dan beban multi-kasus tidak diukur.
- Broadcast diarahkan ke `log`, jadi pengiriman realtime tidak terbukti.
- `LegalCase::generateCaseNumber()` (max+1) tidak diuji untuk pembuatan paralel.
- Jika proses worker dibunuh paksa, sesi database akan rollback saat koneksi
  putus; harness tidak memakai `pg_terminate_backend()`.
