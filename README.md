# 🤖 Chudhary Accounts — AI Accounting Software

Web-based **AI-powered accounting & khata software** for small shops, built with **PHP + MySQL** and the **OpenAI API**.
Record sales, expenses, stock and payments by chatting with an AI agent — in **Urdu, Roman Urdu or English**, by text, voice note or bill photo.

## ✨ Features
| Module | What it does |
|---|---|
| 🤖 AI Agent | Chat, voice notes (Whisper) & bill photos. Records sales, payments, expenses, stock-in, transfers; answers balances; audits books; sends invoices on WhatsApp |
| 🧾 Sales | Invoices (cash / bank / credit), auto stock deduction, printable PDF, public customer link, WhatsApp send |
| 👥 Customers | Receivable ledger per customer |
| 🚚 Suppliers | Purchases (weighted average cost), payables, supplier payments |
| 📦 Stock | Items, low-stock alerts, stock counts, movement history |
| 💸 Expenses | Categories with bill photo upload |
| 🏦 Banking | Multi-currency accounts, transfers, owner capital / drawings |
| 📒 Journal | Full double-entry journal, trial balance, reversals |
| 🔄 Reconcile | Upload bank CSV → auto-match with books |
| 🕵️ Audit log | Who did what and when — nothing is hard-deleted |
| 🔔 Reminders | Daily WhatsApp due-date reminders via cron (Ultramsg) |

## 🧠 How the books work
Every action posts a balanced **double-entry journal** (`inc/accounting.php → post_journal`). Deleting creates a reversal entry, so the history is always complete.

## 🛠️ Tech
PHP 8 · MySQL (PDO) · OpenAI (gpt-4o-mini, Whisper) · Ultramsg WhatsApp API · Vanilla JS · CSS

## 🚀 Install
1. Upload the folder to your hosting (e.g. `public_html/accounts`).
2. Import `install.sql` in phpMyAdmin (all tables are prefixed `ca_`).
3. Copy `db.example.php` → `db.php` and fill in your database details and `$APP_URL`.
4. Log in with `admin` / `admin123` and **change the password immediately** in Team.
5. In Settings add your business name, OpenAI API key and Ultramsg token.

Requires PHP 8.0+, PDO MySQL, cURL and HTTPS (for voice notes).

---
Developed by **[Shahrukh Chudhary](https://shahrukhdev.com)** — WordPress & Custom Web Developer
