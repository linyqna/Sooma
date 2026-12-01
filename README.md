<div align="center">

# 🌿 SOOMA WELLNESS
### *Studio Reservation & Real-Time Quota Management System*

<p>
  <img src="https://img.shields.io/badge/PHP-8.1%2B-A3B2A1?style=for-the-badge&logo=php&logoColor=white" alt="PHP" />
  <img src="https://img.shields.io/badge/PostgreSQL-18.7-8A9A86?style=for-the-badge&logo=postgresql&logoColor=white" alt="PostgreSQL" />
  <img src="https://img.shields.io/badge/JavaScript-ES6%2B-C2C8BE?style=for-the-badge&logo=javascript&logoColor=2F362E" alt="JavaScript" />
  <img src="https://img.shields.io/badge/Figma-UI%2FUX-6E7D6B?style=for-the-badge&logo=figma&logoColor=white" alt="Figma" />
</p>

<p>
  A web-based Pilates studio reservation and class quota management system specifically designed to deliver a calm, structured, and conflict-free booking experience for <b>Sooma Wellness Studio (Malang)</b>.
</p>

</div>

---

## ✨ Background & Solutions

> *"Bringing mindfulness not only into the movement studio, but right from the very first step a member books their class."*

Managing Pilates classes with limited studio space and equipment capacity (*reformer/mat*) often encounters operational bottlenecks when handled manually. **Sooma Wellness Web System** addresses three core studio challenges:

- **Real-Time Quota Visibility** — Members can immediately view accurate remaining class slots without waiting for manual admin confirmation.
- **Anti-Overbooking Protection (Slot-Hold)** — Automatically locks a slot during the checkout process to prevent race conditions when two users attempt to book the last available spot simultaneously.
- **Centralized Studio Operations** — Unifies payment proof verification, instructor schedule management, and participant attendance recaps within a single integrated dashboard.

---

## 🧘‍♀️ Key System Features

### 01. Member & Client Portal
- **Interactive Schedule Exploration:** Filter and browse daily class schedules complete with instructor details, session duration, and live quota indicators.
- **Automated Slot-Hold Mechanism:** Features a checkout countdown timer that secures the selected slot while uploading payment proof, automatically releasing the quota if the timer expires.
- **Reservation Status Tracking:** Monitor booking statuses transparently (`Pending`, `Confirmed`, `Expired`, `Cancelled`) alongside past session history.

### 02. Studio Admin Dashboard
- **Class & Capacity Management:** Flexibly add, update, and configure maximum participant quotas for each class session.
- **One-Stop Payment Verification:** Review uploaded transfer receipts and confirm reservation tickets within seconds.
- **Attendance Control & Manual Override:** Monitor active participant lists per session and perform manual quota adjustments for special studio needs.

### 03. Instructor Portal
- **Integrated Teaching Schedule:** Quick access to assigned class sessions along with detailed timing schedules.
- **Confirmed Participant Roster:** Helps instructors prepare equipment and studio setups tailored to confirmed attendees prior to class.

---

## 🛠️ Architecture & Tech Stack

| Layer | Technology | Role in System |
| :--- | :--- | :--- |
| **Frontend** | `HTML5` `CSS3` `Vanilla JS` `Phosphor Icons` | Responsive (*mobile-first*) sage green interface, slot-hold countdown timers, and dynamic DOM interactions. |
| **Backend** | `Native PHP 8.1+` `PDO` | Modular business logic, session management, and prepared statement queries for SQL Injection protection. |
| **Database** | `PostgreSQL 18.7 (Neon)` | Cloud relational storage for user accounts, class schedules, temporary slot locks, and transactions. |
| **UI/UX Design** | `Figma` | Wireframing, design system creation, and interactive prototyping driven by user research. |

---

## 👥 Development Team

This project was developed by undergraduate students of the **Applied Bachelor (D-IV) in Business Information Systems** study program, Department of Information Technology, **State Polytechnic of Malang** (Semester 3 — *Project-Based Learning*):

| Full Name | Role | Key Responsibilities & Contributions | GitHub |
| :--- | :--- | :--- | :---: |
| **Fitriani** | **Project Manager, UI/UX** | Arranged the PBL project timeline (Trello), designed UI & interactive prototypes (Figma), sliced & integrated the *Admin Instructors* page, and co-authored the Project Proposal and Milestone 1–2 progress reports. | [@lyniqna](https://github.com/lyniqna) |
| **Lucia Torres Kusuma Wardani** | **Backend & Database Administrator** | Built backend logic & served as Lead PostgreSQL Database Administrator (Neon), designed CDM/PDM/ERD, integrated *Customer Timetable* & *Admin Schedule/Class* pages, designed UI for *Admin Schedule* & *Instructor Dashboard*, and acted as liaison with Sooma Wellness. | [@luciakusumaw](https://github.com/luciakusumaw) |
| **Ratih Ramadhani** | **Lead Frontend Developer** | Led the slicing and integration of the majority of application pages, designed the UI for the *Customer About Us* page in Figma, and co-authored the Project Proposal and Milestone 1–2 progress reports. | [@rrworkscom](https://github.com/rrworkscom) |
| **Tiara Pasha Ramadhani** | **UI/UX Designer & Frontend Developer** | Designed UI (*Customer Homepage*, *Admin Dashboard*, *Booking Management*) in Figma, supported & backed up frontend–backend page slicing and integration, and co-authored the Milestone 1–2 progress reports. | [@tiarapsh](https://github.com/tiarapsh) |
