# eTaxMap / LUMIS — User Guide

eTaxMap LUMIS (Land Use & Management Information System) is your LGU's system for the digital tax map, the parcel registry and real property assessment. This guide explains each screen for the staff who use it: the Assessor's office, tax mappers, encoders, appraisers and the Treasurer's office.

> **Status of this guide.** The system is being built in phases. Each section below says what works today and what is still to come. Features marked **Coming** are shown on screen but are not connected yet: nothing you type there is saved.

---

## 1. Signing in

1. Open the eTaxMap address your system administrator gave you.
2. Enter your **username** and **password**.
3. Select **Sign in**.

Your account decides which LGU you see. You never choose an LGU yourself, and you can never see another LGU's data.

To sign out, select your name in the top-right corner, then **Sign out**.

Tick **Keep me signed in on this device** only on your own office computer.

After **5 wrong passwords** in a row, your username is locked for 5 minutes. Accounts are created, reset and deactivated by your LGU's System Admin. A deactivated account is signed out at once.

### Privacy

The system holds personal information protected by the **Data Privacy Act of 2012 (RA 10173)**. Every change is recorded in the audit log with who made it and when. Do not share your account.

---

## 2. Finding your way around

The top of every screen shows:

| Area | What it does |
|---|---|
| **Header** | Your LGU's name and office, the search box, and your name and role |
| **Search box** | Type a PIN, owner name or lot number and press Enter to jump to that parcel on the Tax Map |
| **Module bar** (navy) | Dashboard, Tax Map, Parcels, Import Data, PIN Assignment, Reports, LGU Settings |
| **Right end of the module bar** | Fiscal year, the active SMV schedule, and whether the server is reachable (**API ok**) |

If the module bar shows **API offline** or **API degraded**, the system can't reach its server. Tell your system administrator before you keep working.

---

## 3. Roles

Each user has one role in their LGU. The role decides what you can see and change.

| Role | Typical work |
|---|---|
| **Super Admin** | Platform staff who set up LGUs. Not tied to one LGU. |
| **System Admin** | Sets up the LGU, users, barangays, PIN format and tax rates |
| **Assessor** | Approves FAAS, Tax Declarations and manual PIN overrides |
| **Appraiser** | Prepares FAAS and valuations |
| **Tax Mapper** | Draws, splits and merges parcels; assigns PINs |
| **Encoder** | Enters and updates owner and parcel details |
| **Treasurer** | Views assessed values and tax payment status |
| **Viewer** | Read-only access |
| **Field Staff** | Uses the mobile field app to collect data on site |

Your role is shown under your name in the top-right corner. The module bar only shows the modules your role can use:

| Module | Roles that see it |
|---|---|
| Dashboard | Everyone |
| Tax Map, Parcels | Everyone |
| Import Data | System Admin, Tax Mapper |
| PIN Assignment | Assessor, Tax Mapper |
| Reports | Everyone except Field Staff |
| LGU Settings | System Admin |

If you open a link to a module your role can't use, the system tells you and stays where you are.

### Platform administration (Super Admin)

Super admins manage LGUs at the **/admin** address, not in the main app. They sign in there with their username. On the **LGUs** page they can add an LGU (name, type, region, province, PSGC code, PIN format) or edit one. LGU staff, including System Admins, can't open this panel.

---

## 4. Setting up your LGU (System Admin)

Do this once, before anyone imports or draws parcels. Open **LGU Settings** from the module bar or from the menu under your name.

| Section | What to enter |
|---|---|
| **LGU profile** | Official LGU name, type, province, region, PSGC code and logo |
| **PIN format** | The digit layout of your PINs: province (3), municipality or city (2), barangay (3), section (2), parcel (3). Check it against one of your existing Tax Declarations. |
| **Classification codes** | The standard classes (Residential, Commercial, Industrial, Agricultural, Special) and the colour each one has on the map |
| **Tax rates** | Basic RPT and SEF rates, the active SMV schedule, machinery depreciation and minimum residual value |
| **Users & roles** | Add staff, give each a role, deactivate people who leave |
| **Barangays** | Import the PSGC barangay list, then upload barangay boundaries (Shapefile or GeoJSON) |

Select **Save changes** to keep your edits, or **Discard** to drop them. Settings apply only to your LGU.

**Today:** the forms are shown but **not saved**. **Coming:** saving, logo upload, user management and the barangay import.

---

## 5. Dashboard

The Dashboard is the overview for the Assessor's office.

- **Totals:** number of parcels, parcels with a mapped boundary, parcels without a PIN, buildings and linked businesses.
- **Inventory by barangay:** parcels, missing PINs, missing boundaries, buildings and mapping coverage for each barangay. Select a row to open that barangay on the Tax Map.
- **Data quality checks:** overlapping parcels, parcels whose mapped area differs from the titled area, and likely duplicate owners. Fix these before issuing Tax Declarations.
- **Recent activity:** the latest changes from the audit log.

**Today:** everything shows zero or *No barangays yet* until barangays and parcels are loaded.

---

## 6. Tax Map

The Tax Map is where parcels are viewed and, later, drawn and edited.

### The three panels

| Panel | Contents |
|---|---|
| **Left** | Layers, colour-by, drawing tools and map options |
| **Centre** | The map (street base map from OpenStreetMap). Scroll or use **+ / −** to zoom; drag to pan. The bottom bar shows the cursor's coordinates and a scale. |
| **Right** | **Parcel details** for the parcel you selected |

### Layers

Tick or untick a layer to show or hide it: parcels, barangay boundary, tax map sections, buildings and businesses. The number beside each layer is how many features it holds.

### Colour by

- **Class:** colour by classification (Residential, Commercial and so on).
- **Assessment:** Assessed, For appraisal, Unassessed, Draft.
- **Tax status:** Paid, Unpaid, Delinquent.

The legend in the bottom-left corner explains the colours. A dashed outline means a **draft** parcel that has no PIN yet.

### Selecting a parcel

Select a parcel on the map to open its details on the right:

| Tab | Contents |
|---|---|
| **Info** | Section, lot and block, declared owner, classification, titled area, mapped area and how far they differ, geometry version |
| **History** | Every change to the parcel: boundary edits, splits, merges, PIN assignment, owner changes |
| **Buildings, Business, Docs** | Buildings, businesses and documents on the parcel (**Coming**) |
| **FAAS/TD** | Valuation and Tax Declaration (**Coming**, computed from your approved SMV schedule) |

A mapped area that differs from the titled area by more than 5% is flagged in amber.

### Low-bandwidth mode

On a slow connection, turn on **Low-bandwidth mode** to hide parcel labels and imagery.

### Drawing tools (Coming)

| Tool | Use |
|---|---|
| **Select** | Pick a parcel to see its details (works today) |
| **Draw parcel** | Click to add corners; click the first point to close the shape. New parcels start as **Draft**. |
| **Edit vertices** | Drag a corner of the selected parcel. The old shape is kept in its history. |
| **Split** | Cut a parcel into lots (subdivision). The parent PIN is retired. |
| **Merge** | Combine two adjacent parcels (consolidation). Both old PINs are retired. |
| **Measure** | Click two points to measure a distance |

**Snapping** pulls corners onto neighbouring parcels. **Overlap check on save** warns you before a new boundary overlaps another parcel.

**Today:** the map opens on Rizal province with no parcels. Parcels appear once your tax map is imported.

---

## 7. Parcels

The parcel registry as a table: PIN, lot and block, declared owner, class, area, assessment status and tax status.

- Type in the search box to filter by PIN, owner or lot number.
- Use the **class** and **status** lists to narrow the list.
- Select a row to open that parcel on the Tax Map.
- **Export** (Coming) saves the filtered list as GeoJSON, Shapefile, KML, CSV or Excel.

**Today:** the table shows *No parcels yet* until parcels are imported.

---

## 8. Import Data (Coming)

Brings your existing tax map and records into the system in four steps. Nothing is saved until the last step.

1. **Upload** a zipped Shapefile, GeoJSON, DXF (CAD), Excel or CSV file (up to 200 MB). The system detects the coordinate system, including PRS92 and Luzon 1911, and converts it.
2. **Map columns:** match each column in your file to a parcel field (PIN, lot no., owner and so on).
3. **Validate:** review errors and warnings, such as broken shapes, duplicate PINs, areas that differ from the title, and features outside the LGU. Download the report if you need it.
4. **Commit:** the parcels are written in the background. The import job list shows progress.

---

## 9. PIN Assignment (Coming)

Gives draft parcels their Property Index Number.

- The list on the left shows parcels without a PIN.
- The system suggests the **next free number** in the parcel's section. Two people can never receive the same number.
- **Manual override** lets you enter a specific number, for example to match an existing Tax Declaration. You must give a reason, and the Assessor must approve it.
- **Retired PINs** lists PINs taken out of use by splits and merges. They are never reused.

---

## 10. Reports

- **Parcel inventory by barangay:** parcels per barangay and classification, exportable to Excel. This report fills in as parcels are imported.
- **Coming:** assessment roll by barangay, tax mapping progress, delinquency list from the Treasurer's system, and DILG/DICT exports.

---

## 11. Getting help

- **A screen says API offline:** the server can't be reached. Contact your system administrator.
- **A button says it isn't connected yet:** that feature is still being built. Nothing was saved.
- **You see data that isn't your LGU's:** stop and report it to your system administrator at once. This must never happen.

Report problems to your system administrator with the screen name, what you did, and what you expected to happen.
