# School Manager

School management software for small and medium private schools in Pakistan. It runs in English and Urdu, on phones and computers, and installs on ordinary shared hosting.

![Owner dashboard](screenshots/owner-dashboard.png)

## What it does

- **Students and families:** admissions, siblings grouped as families, CSV/Excel import, promotion, leaving certificates
- **Fees:** fee structures, sibling discounts, free seats, late fines, family vouchers as PDF or WhatsApp link, receipts, daily closing, defaulters, bank reconciliation
- **Attendance:** class attendance that works offline, staff attendance, leave
- **Exams:** date sheets, marks entry, grading, positions and report cards
- **Staff:** monthly payroll with deductions and advances, salary slips
- **Parents:** a parent portal and an Android app, notices, WhatsApp and SMS messages in English or Urdu
- **Finance:** expenses, cash book, owner dashboard and reports in Excel, CSV and PDF
- **Multi-campus:** one install can run several campuses, each user sees only their own

## Tech

Laravel 12, Livewire, Tailwind CSS, MySQL. Android app for parents and teachers. Automated tests with PHPUnit and Playwright.

## Screenshots

| | |
|---|---|
| ![Urdu dashboard](screenshots/owner-dashboard-urdu.png) | ![Fee collection](screenshots/fee-collect.png) |
| ![Report card](screenshots/result-card.png) | ![Timetable](screenshots/timetable.png) |
| ![Payroll](screenshots/payroll-run.png) | ![Parent portal on phone](screenshots/phone-parent-portal.png) |

## About this repository

School Manager is a commercial product, so the full source is private. This repository holds a selection of the code so you can see how it is written. A live demo is available on request.

| File | What it shows |
|---|---|
| `FeeCalculator.php` | How a student's monthly fee is worked out: discounts, free seats, fines and vacation months |
| `VoucherGenerator.php` | Monthly family vouchers, generated in bulk without double billing |
| `BankReconciler.php` | Matching bank statement lines to fee payments |
| `CampusScope.php` | Keeping each campus's fee data separate |
| `ResultCalculator.php` | Exam totals, grades and class positions |
| `StudentImporter.php` | Importing students from Excel with validation and clear error messages |
| `ChatAccess.php` | Who is allowed to message whom (teachers, parents, staff) |
| `Fanout.php`, `FcmClient.php` | Sending push notifications to the mobile app |
| `QueueBuilder.php` | Building the WhatsApp/SMS message queue for parents |
| `MarksEntry.php`, `Vouchers.php` | Livewire screens for marks entry and vouchers |
| `SecurityReviewTest.php` | Tests that check roles cannot see or change what they should not |
