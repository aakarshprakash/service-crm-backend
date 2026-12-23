<?php

/*
| Role → ability matrix (SRS §4). Every API route is guarded with `can:<ability>`;
| technicians and customers are additionally restricted to their own records in
| the controllers/policies.
|
| Office roles:
|   admin            – everything in the company
|   coordinator      – customers, jobs, team, attendance & leave
|   accountant       – accounts, cash, payments, expenses, stock, payroll
|   head_engineer    – supervises technicians: all jobs, team, attendance & leave, stock view
|   hr_executive     – employees, attendance, leave, payroll
|   store_keeper     – stock and assets
|   service_tracker  – call centre: customers and jobs, and technicians' cancel / resume requests (Approvals)
|   staff            – only their own attendance (punch), leave, salary advance and payslips; not in $office below
*/

$staff = ['admin', 'coordinator', 'accountant'];
$office = [...$staff, 'head_engineer', 'hr_executive', 'store_keeper', 'service_tracker'];

return [
    'platform.manage' => ['super_admin'],

    'dashboard.view' => $office,
    'users.view' => ['admin', 'coordinator', 'head_engineer', 'hr_executive'],
    'users.options' => [...$office, 'technician'],                          // names for a pick list
    'users.manage' => ['admin'],
    'settings.manage' => ['admin'],
    'records.hard_delete' => ['admin'], // permanent delete of test entries, once switched on in Settings
    'master.view' => [...$office, 'technician'],
    'master.manage' => ['admin'],
    'master.quick_add' => ['admin', 'coordinator', 'head_engineer', 'service_tracker'], // brand / model from the job form

    'customers.view' => [...$staff, 'head_engineer', 'service_tracker'], // technicians see customers only through their assigned jobs
    'customers.privacy' => ['admin'], // data export / anonymisation requests
    'customers.manage' => ['admin', 'coordinator', 'head_engineer', 'service_tracker'],

    'jobs.view' => [...$staff, 'head_engineer', 'service_tracker', 'store_keeper', 'technician'],
    'jobs.manage' => ['admin', 'coordinator', 'head_engineer', 'service_tracker'],
    'jobs.approve_cancel' => ['admin', 'coordinator', 'head_engineer', 'service_tracker'], // decides a technician's request to cancel
    'jobs.approve_resume' => ['admin', 'coordinator', 'head_engineer', 'service_tracker'], // lets a technician go back to a job they left pending
    'jobs.parts' => ['admin', 'coordinator', 'head_engineer', 'service_tracker', 'store_keeper'], // order part on a job, mark it arrived
    'visits.execute' => ['technician'],
    'punch' => [...$office, 'technician', 'staff'], // v2.1: office staff punch too (geo-fenced attendance)

    // HR (v2.1)
    'self.service' => [...$office, 'technician', 'staff'], // own attendance, leave, payslips
    'hr.view' => ['admin', 'coordinator', 'head_engineer', 'hr_executive'], // attendance register / who's in today
    'hr.manage' => ['admin', 'hr_executive'],                                // correct attendance
    'leave.approve' => ['admin', 'coordinator', 'head_engineer', 'hr_executive'],
    'payroll.manage' => ['admin', 'accountant', 'hr_executive'],             // salaries, employee HR details, payroll

    'estimates.view' => [...$staff, 'head_engineer', 'service_tracker'],
    'estimates.manage' => [...$staff, 'head_engineer', 'service_tracker'], // create, send and record the customer's answer

    // Enquiries (leads) for a repair or a sale, followed up until they become a job or a quotation.
    'enquiries.view' => [...$staff, 'head_engineer', 'service_tracker'],
    'enquiries.manage' => [...$staff, 'head_engineer', 'service_tracker'],

    'billing.walkin' => $staff,
    'expenses.manage' => ['admin', 'accountant'],
    'accounts.view' => ['admin', 'accountant'],
    'books.close' => ['admin', 'accountant'], // count the office cash at day end, locking the day's office entries
    'books.reopen' => ['admin'],              // undo the latest office day close

    'assets.view' => [...$staff, 'head_engineer', 'store_keeper'],
    'assets.manage' => ['admin', 'coordinator', 'store_keeper'],

    'inventory.view' => [...$staff, 'head_engineer', 'store_keeper', 'technician'],
    'inventory.manage' => ['admin', 'accountant', 'store_keeper'],

    // Brand spares: parts the brand bills, and sending the warranty ones back (inspection, RMA, courier).
    'spares.view' => [...$staff, 'head_engineer', 'store_keeper', 'service_tracker'],
    'spares.manage' => [...$staff, 'store_keeper', 'service_tracker'],

    'invoices.view' => [...$staff, 'head_engineer', 'service_tracker', 'technician'],
    'payments.record' => ['admin', 'accountant'], // office collections against an invoice
    'payments.edit' => ['admin', 'accountant'], // correct a receipt's day, collector or method
    'invoices.change_bill_type' => ['admin', 'accountant'], // GST / non-GST on an existing bill
    'invoices.create_for_job' => ['admin', 'accountant'], // bill a job the technician closed without charges
    'invoices.prebill' => [...$staff, 'head_engineer', 'service_tracker'], // an unpaid invoice before the visit, once switched on in Settings
    'invoices.edit' => ['admin', 'accountant'], // change a bill's date, lines, discount and note, while switched on in Settings

    'cash.submit' => ['technician', 'admin'],     // admin can force-close for an unavailable technician
    'cash.view' => ['admin', 'accountant', 'technician'],
    'cash.verify' => ['admin', 'accountant'],

    'reports.view' => ['admin', 'accountant', 'coordinator', 'head_engineer', 'service_tracker'],
    'reports.financial' => ['admin', 'accountant'],
    'notifications.logs' => ['admin'],
    'audit.view' => ['admin'],

    'portal' => ['customer'],
];
