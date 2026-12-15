# Changelog

Notable changes to api-hris, written for developers. There are no version tags.

The `Unreleased` block is generated: each commit runs `php scripts/changelog.php --write --next="<subject>"` first, so the changelog goes in the same commit. Everything under `History` is hand-written.

## Unreleased

<!-- changelog-base: 7c1606d -->
<!-- unreleased:start -->

### Added

- **hris:** recruitment and business trip from the old apps, termination notice and severance fields
- **medical:** medical module from the old ESS, recruitment and business trip fixes
- **organization:** org structure on the old slots, recruitment roles from user groups, trip create wizard
- **ess:** face card, IDP and talent development from HRIS, OM email readers by User Group
- **time:** leave on ESS data, Time ESS menus, Request Leave, PDR and talent development, final test fixes
- **hris:** legacy sync fills the superiors and the position of each employee
- **hris:** big city and regional trip flags on the city master, kept in the legacy sync
- **full-api:** build the _api databases and move the data of one snapshot into them
- **full-api:** read-only archive of old payslips and NPWP address in HRIS
- **full-api:** API v1 for the other applications - employees and masters with one key per application
- **full-api:** API v1 organization structure and personal data changes
- **full-api:** API v1 webhooks with signed deliveries and retries
- **full-api:** employee.created webhook when a New Employee is posted; PTK approvers stay in the recruitment app
- **so:** organization structure rewritten on the HRIS database; no connection to the old databases
- **uat:** loan, termination and new hire stage II rules of the UAT notes of 11-12-2026
- **uat:** new hire organization must be one of the payroll location (Department by Location); job titles by department follow the payroll location
- **uat:** hris:uat-data-fix for migration data (PCN Type codes PRB/PRT to PBT/PMN, family gender by relation, BPJS TK template of each location from the data); the location template is only the default of New Employee
- **uat:** hris:uat-data-fix sets the employment types of termination reasons (end of contract CON, training TRN, probation PBT, retirement PMN) and the master names of old family relation words
- **pcn:** PCN rules of the UAT notes of 11-12-2026
- **masters:** new masters for the Personal Data Center lists, bank account type and blood type; THR base item from the master
- **ptk:** the PTK order of the job level groups follows the job levels and the job title range
- **so:** the level group of an SO slot follows the job level range of its job title
- **uat:** KPP, BU BPJS TK and BU BPJS Kesehatan by any combination of company, work location, payroll location and job level; PPh 21 Template members (company template for New Employee and PCN, refused without one); C&B Diary type PPh 21 Template; hris:pph-template-members; NewEmployeeTest follows the UAT rules and an ID given by the system stays on edit
- **payroll:** a Salary month can have its own cut-off date at Generate (normally the 15th of the Payroll Policy); kept with the month until ungenerated
- **uat:** hris:uat-data-fix sets PTK Rule Lowest Requester Group MGR to E (E1-E4)
- **full-api:** Evan team modules without old databases; C&B Proposal Settings and payroll endpoints for the portal
- **uat:** hris:uat-data-fix fills the points of job levels without points (1A-5E in the C bands, I2, J after I1)
- **full-api:** recruitment masters, HRIS member rules for C&B, Time Management via ESS API
- **uat:** hris:uat-data-fix sets Golongan Job Level Group MGR to E
- **installer:** hris:legal-masters export/import of the legal and general masters for a new installation (tax, BPJS, minimum wages, general lists; no company, employee or salary data)
- **pph21-final:** a move to another company that came after the last month at the old company was posted is a PPh21 Final case (reason Transfer, old company, months at the old company; id = the PCN to the new company)
- **api:** v1 data for the Face Card of mobile ESS
- **pcn:** a PCN posted before its effective date waits (scheduled) and changes the employee on that date
- **medical:** nationality criterion for medical templates; reschedule decision keeps requester reason
- **api:** superior filters on employees, inactive detail rows and paged leave balances
- **uat-1212:** Loan Type allowed locations/job levels checked at save and upload; BPC counts the living family by the Business Group rules (spouse, parents, maximum children, child age); Salary Template members by company, location and employment type used by New Employee; C&B Diary takes items by criteria only; no H+2 KPP policy; hris:uat-1212-fix fills the PCN Type rules and the salary template members with a backup and an audit row
- **uat-1212:** Salary Template members by the combination each template chooses (checked on save), members from a start date, SK with basic 0 accepted, BPC rules per Business Group, fix command makes the 5 templates
- **family:** Employment Status takes the master and the Yes/No of the migrated rows (alias), for the BPC rule Belum Nikah and Not Working
- **uat-1212:** hris:uat-1212-fix --loan-types fills the loan type members of the user from the location and level masters and makes FKMK, GPS and COP inactive
- **bpc:** amounts per business group (own rows first, then rows of no group); persons by the group rules (female alone, child up to the age, Belum Nikah and Not Working, maximum persons); a location city kept by its name finds its province; fix command reads a matrix file
- **bpc:** a business group with its own BPC persons rules uses them; the other groups follow the Payroll Policy
- **bpc:** hris:uat-1212-fix --bpc-areas puts Bali with NTT/NTB and Maluku with Sulawesi
- **bpc:** the islands of a business group may differ (bpc_island_map, e.g. FR BALI=JAWA); fix command --bpc-island
- **thr:** hris:uat-1212-fix --thr-natal adds the THR Setup NATAL of the old Natal group (checked as a save from the form); --thr-simulate calculates it without saving
- **thr:** THR NATAL excludes trainees (TRN); --thr-natal brings an existing setup in line
- **reports:** Salary Analysis also gives generated results that are not posted yet (is_posted No), to check a month before Post
- **leave:** unpaid leave approvers from user group right and data scope
- **payroll:** pay after the resign month by menu - Monthly Salary Terminated Employee (re-final, A1 corrected) and Mantan Pegawai (Pasal 17 x bruto, BP 21 PDF); THR Name tax of terminated employees, default Mantan Pegawai; Other Income refuses a leaver who was not processed for the month
- **payroll:** Monthly Salary Terminated Employee Ungenerate keeps the employee processed, so his rights can be posted in Other Income (a processed result stays locked; the user, 12-12-2026)
- **pph:** e-Bupot BP 21 Mantan Pegawai report (posted entries and THR paid as Mantan Pegawai); THR report rows say mantan or re-final
- **pph:** a PPh 21 Template that ends after the resign month extends the tax period: the resign month stays TER, the THR in the end month gives the final tax of the year (as the old HRIS PPh 21 end date)
- **termination:** a resignation told after the payroll of its month was posted can be posted (that salary stays, the final tax goes through PPh21 Final); Employee Type "Basic Salary May Be 0" lets a New Employee such as Magang have a basic salary of 0
- **new-employee:** a late hire who started in the last closed payroll month is taken; the first open payroll pays those days too (as the old HRIS)
- **new-employee:** the list takes date_from/date_to on the join date (period filter)
- **thr:** THR setup Excluded Business Groups - employees of a company in an excluded business group get no THR from that setup (Sugarcane at Christmas)
- **thr:** THR setup Applies To (All employees, Company, Work Location, Business Group) with codes of the chosen master, in place of Excluded Business Groups
- **thr:** Member Type Criteria by Business Group (the group of the employee's company)
- **pay-item:** Monthly Upload Replaces - an Individual item set by Individual Salary Changes whose monthly upload replaces the current amount of that month (Premi Muatan)
- **salaries:** GET salaries takes employee_no to read one employee
- **thr:** Tax of Terminated Employees gets TER as the default: a leaver whose tax period ended before the THR month is taxed as an employee and his final stays (as Proint; the user, 13-12-2026)
- **violation:** TP Deduction Start month on a violation whose level lowers the performance allowance; Payroll Policy decides the months allowed: the running payroll month or the next (default) or from the running month without a limit; payroll uses the chosen month (the user, 13-12-2026)
- **termination:** a business trip in ESS after the effective date blocks the termination
- **pph:** Link to Payroll in PPh-21 Employee Define - Yes: the bruto, BPJS and PPh of the months of the PPh-21 Income Master come from it, not from the salary process (UAT 09-12-2026 point D, the user 13-12-2026); a month already processed stays locked
- **dinas:** a rental car is issued directly, without Book and requester confirmation
- **recruitment:** placement check before an Offering and psychotest report as PDF

### Changed

- **reports:** Q::text without the deprecated stripTrailingZeros (a deprecation on every call); Salary Slip of a month 16.6 s -> 3.5 s, same text
- **hris:** read ESS pulls through the ESS API
- **payroll:** Generate reads only who can be in the payroll (not left, left in the last 12 months, Terminated Employee of the month, or already in the run) instead of every employee of the years; checked: THR Natal 854, Salary Nov 3,201 and Dec 3,167 all inside
- **thr:** the processed salary of the THR month is read in one query for the loaded employees

### Fixed

- **hris:** show approver and poster names, preview next numbers from the server
- **hris:** keep every personal data center list on the server, fix rehire and labor cost
- **dinas:** candidate trips wait for the requester's confirmation, file responses no longer fail
- **roles:** take OM and Special Access superiors from roles and employee data, not the structure
- **so:** the organization paths are known in HRIS, so the screens work on 3388 without the old route file
- **masters:** Other Attributes and Other Status take their master; PTK Order A-J
- **hris:** key change covers daily wages and old payslips; PDC shows the last 4 of a number as stored; tests follow the UAT rules (PDC approval, loan installment rounded down, schedule items, C&B exception items)
- **so:** a job level without points stays a valid start/end of a job title range; slots without a job title are marked needs_mapping
- **business-trip:** city check and hotel GL initials on the HRIS masters
- **payroll:** the months before a migrated PCN (no old values kept) take the job of the last posted slip, so Generate again pays the last month at the old company with the final Transfer tax
- **business-trip:** issued replacement waits for its own realisation; rejected reschedule per side
- **business-trip:** upload folders from env, supplier cancellation file, notifications without the old database
- **medical:** family ids, relations and repeated template re-generate
- **payroll:** the yearly tax counts no income for a month posted without the employee (paid the next month) and counts an imported join month paid again by the next imported month once
- **payroll:** a negative amount of an Income item (migrated I07 Rapel (+) -641.060) is a negative income: it lowers the gross, the BPJS TK base and the bruto, and the slip shows it as Income -641.060 (as the old HRIS)
- **time:** leave posting, leave regulation grade groups and attendance correction setting read HRIS, not the old database
- **payroll:** an employee without salary data (no basic salary and no posted Salary Decision up to the month) is not processed at Generate or Post and is listed in Message Error
- **payroll:** the minimum wage of a location is found by the city code or name in any case (278 active employees on 3388 had a location with the city name, UMR 0)
- **kpp:** the server refuses a KPP record added, changed or removed by hand (records API and the legacy update_employee_kpp); only a PCN, a New Employee or the KPP mapping write it
- **pcn:** a PCN Number with other characters than letters, digits and / . _ - gets a clear message
- **business-trip:** dashboard channel cards group by travel agent
- **payslip:** ESS payslip components from the HRIS salary items
- **tax:** THR and bonus are irregular income in the yearly tax: a death makes only the regular neto a year and adds the irregular neto once
- **migration:** an old loan without an approval (still paid by the old payroll) comes over approved on its loan date; the approval stamp of the move of the old HRIS (27-11-2026) becomes the loan date too
- **medical:** a family member with the work status WRK (the master code since 12-12-2026) counts as working
- **tax:** the yearly PPh 21 follows the user's PPh sheets: THR/bonus of netto months stay out of the tax allowance, a death makes all neto a year, job cost not rounded
- **migration:** THR/bonus of the old HRIS is counted once: it is already in the migrated salary slips, so its own runs are not imported and do not count in the final PPh 21 (item 07 was doubled)
- **thr:** findings of THR Setup - THR Item Master takes only items calculated by THR; THR Name keeps THR Date and Proportional Days; the THR run list shows the Generate choices and hides emptied migrated runs; THR Analysis rows carry KPP, religion and PTKP
- **new-employee:** a salary amount sent as the number 0 no longer stops the save (TypeError)
- **new-employee:** no salary item amounts (a Magang with basic 0 from the upload) no longer stops the save
- **new-employee:** saves sent together by the upload no longer deadlock on the New Employee lock row
- **pcn:** a PCN that only changes the employment type (Lulus Probation) posts into a month whose salary is posted; the posted month stays, a processed month still blocks
- **thr:** the THR is taxed with the salary of its own month when that salary is processed first (Proint), else with the month before
- **thr:** the THR is always taxed with the salary of its own month, counted now when it is not processed yet (the user, 13-12-2026)
- **thr:** the THR tax uses the posted salary of the month before when there is one, else the salary of the THR month (the user, 13-12-2026)
- **thr:** the THR tax uses the salary of the THR month when it is processed before the THR, else the posted month before, else the month counted now (the user, 13-12-2026)
- **thr:** Post keeps the salary the THR was taxed with at Generate, so a salary processed again after the THR does not change the THR tax (as Proint; the user, 13-12-2026)
- **thr:** the THR tax on the THR month takes the month without its upload items (Editable / upload replaces), as Proint taxed the THR before the uploads (THR Natal 2026 simulation: 826 of 836 as Proint; the user, 13-12-2026)
- **thr:** the THR tax base is the posted month before less its upload items that are not wages (Non Upah, e.g. Insentif Kinerja), without processing the THR month first (THR Natal 2026: 826 of 836 as Proint; the user, 13-12-2026)
- **payroll:** rule check loads only the employees of the month
- **reports:** a payroll report writes its audit row last, so it does not lock the audit chain while it reads
- **new-employee:** an item paid from the salary decision that Salary by Criteria maps to the job (e.g. Biaya Lokasi) goes into the first salary decision at Post; 16 hires of 12-12-2026 had none, so the payroll never paid it
- **thr:** without a posted month before, the THR tax base is the current salary of the THR month (basic and taxed fixed items, whole month, no benefits or non-wage uploads), as the Current columns of Salary Analysis (THR Natal 2026: 828 of 836 as Proint; the user, 13-12-2026)
- **thr:** a resign date in the THR month with the final already done the month before (a Transfer of the 1st) taxes that final again with the THR, as Proint (THR Natal 2026: 836 of 836 as Proint; the user, 13-12-2026)
- **uat:** UAT 20261209 (3) - termination BRD guards (processed payroll, later records of other modules, medical document date, Last Working Date, PDC tab for Open), PCN department by work location, PPh-21 Employee Define handlers, KPP Changes, BPJS membership forms and Excel, PPh Annual per A1, PPh Final in parts, Income Master (KPP, active only, New/Edit/Delete), Last SPT for active only and money separators, KPP change makes the month before final, Prepare Transfer hint, KPP Master once, loan subsidy applied once (employee loan = amount x share), loan filters and elimination, salary item columns, slip deductions by code, job history end dates and company; also the pen-test hardening of 13-12-2026
- **thr:** Other Income takes an item calculated by THR (T01, T04) for the THR month, also 0, as the override of the THR formula (0 = no THR) without changing the THR setup; the monthly payroll never pays it (the user, 13-12-2026)
- **security:** data scope for the Medical run unpost and the old-module proxy (pentest #4, #6)
- **security:** data scope also on open trip routes and on nik_staff records
- **payroll:** December 2026 compare - TP right from the Start Date only for one not paid here before it (I31 1.43x for 10); each month judged by the cut-off of its own run (November days paid twice to 2 joiners of 15-11)
- **payroll:** sequence guards - a salary month cannot be unposted/ungenerated while a later month is processed; a THR not after its month's salary is processed; New Employee unpost also blocked by a processed payroll (the user, 13-12-2026)
- **payroll:** TP right from the effective date of the salary decision that gives it (not the Start Date); the carry follows last month's payroll (paid last month: start on the 1st; not paid: from the join date), not the cut-off; a PCN gives the Salary by Criteria amount of the new job from its date; New Employee criteria by the join date (the user, 13-12-2026)
- **medical:** tolak approve OM pada klaim yang sudah disetujui
- **idp:** require at least one development target
- **pph-income:** the Income Master of months before the payroll is allowed while later TER months are posted; refused only by the months themselves, December, the resign month or a posted final (company move) - December 2026: Jan-Apr income of 33 employees who came in May (the user, 13-12-2026)
- **letterhead:** the Letterhead logo is a picture field (PNG, JPG or WebP up to 300 KB) instead of text of 255 characters, so a real logo can be saved (team Evan, 14-12-2026)
- **medical:** Revise keeps the claim lines that were already there
- **dinas:** cancel a trip from HRIS without the old employee table

### Other

- HRIS: initial clean snapshot (code only, no data)
- HRIS backend update 08-12-2026: ESS payslip from HRIS, BPJS membership history, loans per salary item (D01/D02), late-hire import fix, Salary by Schedule not prorated again, Labor Costing fix
- HRIS backend update 09-12-2026: Policy PCN Effective Date, loans as the old HRIS (rounded up, last installment = rest, import from the old schedule), written-off loans not taken by payroll
- HRIS backend update 10-12-2026: THR like Blue, Employee ID numbering, PCN and transfer tax, BPJS, payroll speed, medical claims scope
- HRIS backend update 10-12-2026 (2): payslip by e-mail, loan spare part rules and list, PCN work location start date
- HRIS backend update 10-12-2026 (3): Loan Application by Tenor or by Amount, Laravel 12 and security updates
- HRIS backend update 11-12-2026: TKA follows nationality, BPJS TK UMK wage base, End Schedule, Generate in a posted month
- HRIS backend update 11-12-2026 (2): Generate fix, BPJS TK JP Wage Cap list and locked rates
- HRIS backend update 11-12-2026 (3): payroll month lock, PCN acting and KPP rule, termination ends BPJS and tax records, PPh-21 Income Master, Time Management, Mass Salary Changes, New Employee and PDC validation
- HRIS backend update 11-12-2026 (4): every Personal Data Center save is a Personal Data Change, ESS API for personal data changes
- wip(migration): full import of every year of the backup (THR/bonus history with totals from the items, PTKP changes, basic stop) and hris:full-merge that adds it to 3388 without changing what is there; a migrated THR keeps the TER of its salary month apart

<!-- unreleased:end -->

## History

### 2026-12-08 · snapshot 7c1606d

The Unreleased changes up to the clean snapshot (code only, no data); their commits are not in this repository.

#### Added

- **dinas:** add employee requests and golden-ticket approval
- **dinas:** add candidate family history and remove booking deadline
- **dinas:** complete booking changes and reschedule workflows
- **dinas:** autocomplete and result cap for transport location lookup
- **dinas:** add OM work queues, inbox and trip claim
- **dinas:** enforce the OM claim everywhere and add claim take-over
- **employee:** add the work phone number to the profile
- **dinas:** align trip rules with ESS and add arrival time
- **dinas:** mirror the visibility, rejection notice and refund changes from ESS
- **dinas:** push trip events to the phone
- **violation:** add transaction number, end date and list filters
- **dinas:** add badges to the trip list and detail
- **dinas:** require a refund amount per issued passenger on trip cancel
- **dinas:** add a refusal code to dinas error responses
- **api:** select the message language from Accept-Language
- **salary-adjustment:** lock posted months and add status, edit and delete
- **dinas:** add refusal codes and translations to cancellation
- alamat npwp in new employee form
- **dinas:** add refusal codes and translations to booking rounds
- **loan:** add approve, reject, loan number and header filters
- **loan:** add edit, delete, cancel, unapprove and share columns
- **dinas:** add refusal codes to booking, reschedule, request and rule checks
- **dinas:** fall back to superior 2 when superior 1 is missing
- **perusahaan:** add a per-company attendance backdate limit
- **perusahaan:** add a per-company limit on approved attendance corrections
- **cron:** add a secret-header endpoint for the unbooked dinas reminder
- **perusahaan:** save attendance correction settings in mst_setting_attendance
- **talent-request:** manage the PTK rule per company
- **dinas:** notify the superior, requester and OM by push and email
- **email:** add HRISEmailService and the HRISEmail template
- **dinas:** accept a drop-off time on a rental car
- **dinas:** accept an airport in the leg city's province
- **dinas:** list airports of the picked city's province
- add nama in bonus/thr
- **dinas:** use typed cities for bus, train and ship
- **dinas:** accept several booking and ticket files
- **dinas:** accept request type flags on the golden ticket admin API
- **dinas:** hide province rows from the city list with city_only
- **medical-template:** add klaim_keluarga_oleh, which employee gender claims for the family
- **medical-template:** maternity for the wife or the employee herself, up to child number max_anak
- **dinas:** add flight number, rescheduled status and travel agent at issue
- **dinas:** add cancellation approver name to trip detail
- **dinas:** add available and mime_type to booking and ticket files
- **dinas:** show booking, reschedule and cancellation status on the trip lists
- **dinas:** let train and ship use stations and ports
- **dinas:** send the actual return date on the trip list row
- **dinas:** refuse destination edits once booked or started
- **dinas:** paginate location and city pickers
- **medical:** prorate inpatient rooms on template balances again
- **medical-template:** room limit per day on inpatient lines
- **medical:** HR revises a claim before approving it
- **dinas:** add the domestic flag to the kota list
- **dinas:** typed travel agent, issue provider and supplier cancellation form
- **employee-profile:** add POH edit/delete and emergency contact delete
- **employee-profile:** add POH edit and delete endpoints
- **employee-profile:** add emergency contact delete endpoint
- **dinas:** add the country-code map to the shared config
- **medical-template:** employee types that may claim for the family
- **dinas:** refuse inactive cities on new trips and legs
- **payroll:** add template gaji aktif filter and tipe pinjaman delete
- **report:** return bupot TER and final per KPP with NPWP from coretax
- **report:** add PDC report builder
- **personal-salary:** add status, approval flow and salary letter number
- **payroll:** warn about open loans when posting salary
- **bonus-thr:** show preview, employee info and group filter on detail and report
- **violation:** add deduction start month and deduction setting per warning level
- **loan:** filter loan detail by periode and return max_amount
- **violation:** filter by several statuses, guard approve and reject, delete deduction setting
- **bonus-thr:** search the bonus/THR list by NIK or name
- **ess-master:** add delete to eight ESS masters
- **employee:** add job history dates and salary status
- **payroll:** add ungenerate_gaji endpoint
- **employee:** add deduction start to violation Excel upload
- **employee:** add Used Up medical plafon status and period_status
- **employee:** return the company in personal data center rows
- **report:** add current and history mode to PDC report builder
- **report:** add salary history to PDC report builder history mode
- **employee:** return terminasi in employee_workforce
- **employee:** support period and renewal for staff types with a period in employee movement
- **payroll:** add Last SPT CRUD with approve and cancel
- **violation:** add periode_terkunci flag to violation list
- **pdc-report:** add From / To fields to PCN history
- **medical:** add edit access for medical request revisions
- **access:** use the merged OM transport and accommodation keys
- **access:** add upload action for Upload Attendance
- **access:** accept the merged OM screen keys on dinas routes
- **payroll:** add ungenerate endpoint for bonus/THR
- **medical:** add revise access for medical process
- **pcn:** edit, delete and status actions for employee movement, block posted payroll and resigned staff
- **pcn:** require and validate salary on the PCN form
- **pcn:** check mappings when a PCN is saved, not only on approve
- **bank:** filter company bank accounts by kode_perusahaan
- **salary:** add upah_before and iod to personal salary detail
- **bpjs:** add additional family to BPJS Kesehatan
- **personal-gaji:** add active employee list endpoint
- **salary-adjustment:** allow every active salary component in adjustments
- **termination:** export BPJS TK NA upload file
- **dinas:** one head action per O.M business trip process
- **employee:** export BPJS TK lanjutan upload file
- **salary:** allow Tunjangan Prestasi in personal salary updates
- **payroll:** add PPh 21 final generate preview and saved results list
- **employee:** export BPJS TK baru upload file
- **report:** add NIK filter to PDC report builder
- **pdc-report:** add code-only and name-only modes for master fields
- **dinas:** add requester key actions and cancel, refund, finish routes
- **pcn:** allow Tunjangan Prestasi in PCN salary rows
- **payroll:** return PPh 21 final rows from generate and add save endpoint
- **new-employee:** skip bank checks for CASH, check start date and skip zero salary
- **violation:** refuse violations dated after the employee's resign date
- **salary-adjustment:** component name, Processed status and edit of period and component
- **new-employee:** save is_fresh_graduate from job experience
- **new-employee:** add nama next to every code in new employee reads
- **new-employee:** return bpjs kes additional family in new employee detail
- **new-employee:** create leave plafon, medical carry-over and login account on approve
- **new-employee:** edit and batch delete new employee drafts

#### Changed

- **dinas:** send Dinas notification emails through HRISEmailService
- **dinas:** rename golden ticket to a shared table with per-type flags
- **new-employee:** stop collecting ethnicity on the new employee draft
- **access:** point OM routes at the hris_web.om keys
- **access:** give dinas assign room and create room their own keys
- **dinas:** rename target access table to special access
- **medical-template:** close generate assignment endpoint
- **om:** merge transport and accommodation access keys
- **dinas:** drop old om_dinas_reservation keys from access routes
- **dinas:** drop the claimed-by-other check and open the O.M lookups

#### Fixed

- **report:** correct monthly tax report payload
- **dinas:** copy the reschedule fee to every passenger at issue
- **dinas:** stop empty booked edits blocking Issue and tighten provider, passport and notice rules
- **report:** expose final withholding report headers
- **report:** match final withholding rows to the Coretax template
- **report:** return headers and npwp_pemotong from report_final_by_kpp
- **dinas:** stop pushing the unbooked reminder to the phone
- **salary:** add search and page size to personal salary list
- **access:** map six routes that had no access entry
- **dinas:** give each cancellation refusal one meaning
- **loan:** filter by several statuses and refuse posted months
- **employee:** apply UAT 07 fixes to new employee, PCN, salary update and violation
- **dinas:** return a refusal when provider validation refuses a row
- city options for destination
- **dinas:** hide Bengkulu, Jambi, Yogyakarta and Banten from city options
- **dinas:** accept an empty reason on reschedule and booking decisions
- **dinas:** make the transport re-book reason optional
- **dinas:** record the requester as canceled_by on trip cancellation
- **dinas:** hide country rows from the city picker
- **medical:** refuse a second claim for the same type, patient and receipt date
- kota master data
- **npwp-perusahaan:** validate input and use the aktif NPWP of a KPP
- **biaya-jabatan:** pick biaya jabatan by tanggal_awal and tanggal_akhir
- **biaya-jabatan:** treat maximum biaya as a monthly cap
- **violation:** use start date + period as end date and check every active violation
- **salary-adjustment:** only allow editable active components and fix upload row numbers
- **new-employee:** accept an identity card without an expiry date
- **access:** point save_update_salary_form at an existing key
- **employee:** limit new employee contacts to one per type and usage
- **payroll:** refuse ungenerate_gaji when a later month is posted or paid
- **employee:** lock the violation deduction once its month is posted
- **report:** set status bukti potong from termination, not KPP start
- **report:** fill Jumlah Bulan Bekerja with 12 for FullYear rows
- rename typo key
- **payroll:** ignore canceled Last SPT in PTKP check and PDC report
- **employee:** add spt to save employee
- **payroll:** refresh bonus join and resign dates on posting, unpost by row id
- **access:** map the employee BPJS Kesehatan detail routes
- **ess-master:** add the missing audit columns on three ess master tables
- **employee:** return new employee save errors as lists and note one contact per type in template
- **pcn:** keep acting on edit, search open PCNs by name and survive missing relations
- **bonus-thr:** pass the process date to the posting salary lookup
- **loan:** skip eliminated installments in payroll and split PDC loan amounts
- **bonus-thr:** count PPh on the bonus only, TER rate from salary plus bonus
- **personal-salary:** show all salary components in personal current salary
- **personal-salary:** show salary by criteria in personal current salary
- **personal-salary:** show nomor_surat per component in personal current salary
- **personal-data-center:** treat terminated employees as inactive in status filter
- **ess:** read the real column names for medical type and patient in the medical lists
- **personal-salary:** refuse resigned employees, recheck UMR on approve, require salary_template on upload
- **payroll:** stop save_gaji creating duplicate salary rows and overwriting posted salary
- **payroll:** allow bonus items mapped as editable in salary adjustment
- **new-employee:** accept tunjangan prestasi and salary by criteria components
- **personal-salary:** match the salary update template by kode_template_gaji instead of name
- **violation:** lock edit once salary is posted and check end date
- **payroll:** keep bonus and allowance items out of the saved salary
- **violation:** refuse delete of non-pending rows and unposting once payroll is processed
- **payroll:** lock salary save and ungenerate per month and add duplicate cleanup command
- **payroll:** add unique key on trn_gaji_final per nik and month and map duplicate-key error
- **report-builder:** show a Job History item for every company, position or type change
- **violation:** end date is the period in months minus one day
- **hr-master:** return nama_npp in NPP BPJS by kriteria lists
- **payroll:** limit salary adjustment components to Editable type
- **dinas:** confirm candidate trip bookings when O.M books
- **personal-salary:** send null prorate for components without a salary row
- **access:** accept the Medical Request edit key on revise_medical

#### Other

- merge from test-dd
- update
- update
- update
- update user_compensation
- update for employee workfoce
- update for pcn
- move pcn history to workforce
- update view an dupdate terminatiojn
- update approve termination and pph income master
- updat enew employee
- update
- update
- update
- update
- remove kode_perusahaan
- update
- update
- update
- update
- revert back
- update sorted salary component
- update
- update
- update for payroll
- update
- update
- update
- updat etp
- update for bpjs addition
- update
- update
- update
- update
- update
- update
- update
- banyak kali pushnya
- updat efor bpjs kes and bpjs tk
- update
- update
- update
- update
- input
- uupdate
- upadte
- update
- update
- update for pajak
- update report
- update
- update report
- update
- update for bonus thr
- update
- update
- update termination
- update
- update
- changelog
- update

Changes before 2026-11-04 are in `git log`.
