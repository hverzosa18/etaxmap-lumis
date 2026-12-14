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

After **5 wrong passwords** in a row from the same place, your username is locked there for 5 minutes; colleagues signing in from elsewhere are not affected. Accounts are created, reset and deactivated by your LGU's System Admin. A deactivated account is signed out at once. If you leave the system open for a long time, your session expires and the sign-in page comes back; sign in again and you return to the page you were on.

### Privacy

The system holds personal information protected by the **Data Privacy Act of 2012 (RA 10173)**. Every change is recorded in the audit log with who made it and when. Do not share your account.

---

## 2. Finding your way around

The top of every screen shows:

| Area | What it does |
|---|---|
| **Header** | Your LGU's name and office, the search box, and your name and role |
| **Search box** | Type a PIN (with or without dashes), owner name, lot number or title number and press Enter. One match opens on the Tax Map; several matches are listed so you can pick one. Part of a name is enough. |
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
| **LGU profile** | Your income class, the name of the assessor's office, and the logo or official seal (PNG or JPEG, up to 2 MB) shown in the header. The LGU name, type, region, province and PSGC code are set by the platform administrator; ask them if one is wrong. |
| **PIN format** | The digit layout of your PINs, for example province (3), municipality or city (2), barangay (3), section (2), parcel (3). Reorder segments with the arrows and set each one's number of digits; the template at the top shows the result. Barangay, section and parcel are required. Check it against one of your existing Tax Declarations. |
| **Classification codes** | Your property classes: a short code (R, C, I, A, S…), the name, and the colour used on the map. Codes must be unique. |
| **Tax rates** | Basic RPT (up to 2%) and SEF (up to 1%) rates, the active SMV ordinance and its effective year, machinery depreciation and minimum residual value |
| **Users & roles** | Add staff, give each a role, reset passwords and deactivate people who leave (see below) |
| **Barangays** | Your barangays and whether each has a boundary on the map: **Uploaded** (official file), **Traced (provisional)** (drawn from your parcels until the official file is uploaded) or **Not uploaded**. Upload boundaries here (see below). |

Select **Save changes** to keep your edits, or **Discard** to drop them. If something is not allowed, for example a tax rate above the legal limit, the message says what to fix and nothing is saved. Settings apply only to your LGU, and every change is written to the audit log.

### Uploading barangay boundaries

1. In **Barangays**, select **Upload boundaries**.
2. Choose a zipped Shapefile (the .shp, .shx, .dbf and .prj files in one .zip) or a GeoJSON file.
3. If the Shapefile has no .prj file, choose its coordinate system. Most NCR and Luzon files are PRS92 zone 3. Ask your GIS provider if unsure.
4. Select **Upload and read file**. Reading takes a few seconds, or up to a minute for large files.
5. Check the shapes. eTaxMap suggests a barangay for each shape from its PSGC code, or from its name. Green shapes on the map are matched, red ones are not. Select a row to zoom to its shape, and change the barangay where the suggestion is wrong. Leave shapes that are not barangays as **Not a barangay / skip**.
6. Select **Save**. Boundaries already on the map for those barangays are replaced, and you are asked to confirm first.

The boundaries then appear on the Tax Map's **Barangay boundary** layer. Uploaded boundaries replace outlines traced from parcels.

### Managing users

- **Add user:** enter the person's name, a username (lower-case letters, numbers, dots or dashes), email and role. eTaxMap suggests a strong initial password; it is shown **once** after saving. Give it to the person privately.
- **Change a role** with the drop-down in their row. Their access changes at once.
- **Reset password** makes a new password, shown once, and signs the person out of every device.
- **Deactivate** someone who has left. They are signed out and cannot sign in until reactivated. Their past work and audit history stay.

You cannot deactivate yourself or remove your own System Admin role, and the last active System Admin cannot be removed. This keeps your LGU from being locked out.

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
| **Centre** | The map. Scroll or use **+ / −** to zoom; drag to pan. The bottom bar shows the cursor's coordinates and a scale. The map remembers where you were until you sign out. |
| **Right** | **Parcel details** for the parcel you selected |

### Layers

Tick or untick a layer to show or hide it.

- **Parcels** appear when you zoom in to street level (zoom 17 or closer); further out, the map says *Zoom in to see parcels*. Only the parcels around what you are looking at are loaded, so the map stays quick on a slow connection. The number beside the layer is how many are loaded.
- **City boundary** is the edge of your city or municipality: all barangay outlines merged into one.
- **Barangay boundary** shows each barangay's outline, with its name. On your first visit the map opens framed on your barangays.
- While some outlines are only traced from parcels, a note under the layers says so. Traced outlines follow the parcels, not the legal boundary; uploading the official file replaces them.
- **Tax map sections**, **Buildings** and **Businesses** come in later phases.

**Base map:** choose **Street** (OpenStreetMap) or **None**. **Satellite** waits on the imagery licence.

### Colour by

- **Class:** colour by classification (Residential, Commercial and so on). Parcels not classified yet, such as those brought over from the old GIS app, are grey.
- **Assessment:** Assessed, For appraisal, Unassessed, Draft.
- **Tax status:** Paid, Unpaid, Delinquent. Shown only to Assessors and the Treasurer.

The legend in the bottom-left corner explains the colours. A dashed outline means a **draft** parcel that has no PIN yet.

### Selecting a parcel

Select a parcel on the map to open its details on the right:

| Tab | Contents |
|---|---|
| **Info** | Barangay, section, lot and block, survey and title numbers, declared owner, classification, titled area, mapped area and how far they differ, remarks, version and when it last changed |
| **History** | Every change to the parcel, newest first: who made it, when, and each field's old and new value (owners and barangays by name). **Show older changes** goes further back. Changes to tax status appear only for Assessors and the Treasurer. |
| **Buildings, Machinery, Businesses, Documents** | What is on the parcel (**Coming** in Phase 3) |
| **FAAS/TD** | Valuation and Tax Declaration (**Coming**, computed from your approved SMV schedule) |

The mapped area is computed by the system from the parcel's shape. When it differs from the titled area by more than your LGU's tolerance (10% unless your System Admin changes it under **LGU Settings → Tax rates**), the parcel shows **Check area** and the Info tab explains the difference.

### Editing a parcel's details

Encoders, Tax Mappers and Assessors see **Edit parcel** below the details. You can change the barangay, lot, block, survey and title numbers, declared owner, classification, titled area, assessment status and remarks.

- **Declared owner:** type part of the name; spelling mistakes are fine. Choose a match, or **Add as new owner** if the person or company is not listed yet. Check the matches first, to avoid entering the same owner twice.
- **PIN:** only Tax Mappers and Assessors can change it. It must follow your LGU's PIN format, and no two parcels can share one.
- **Assessed** status is set when a FAAS is approved, not by hand.
- Problems are shown under the field to fix. Nothing is saved until every field is right.
- **If someone else saved the same parcel while you were editing,** your changes are not saved, so theirs are not overwritten. Choose **Load their version** and make your change again.

Every save is recorded with your name and the time. To change a parcel's shape, use **Edit shape** in the drawing tools (below).

### Low-bandwidth mode

On a slow connection, turn on **Low-bandwidth mode** to hide parcel labels and the base map. Parcel numbers (the last three digits of the PIN) appear on each parcel when you zoom in very close.

### Drawing tools

Tax Mappers and Assessors can draw and edit shapes. Everyone can select parcels and measure.

| Tool | Use |
|---|---|
| **Select** | Pick a parcel to see its details. |
| **Draw parcel** | Click on the map to place each corner, then click the first corner to finish. Adjust corners if needed, check the barangay, and select **Save as draft**. The barangay is filled in from the barangay outline the shape lies in. The lot number and class are optional, and the PIN is given later in PIN Assignment. |
| **Edit shape** | Select a parcel, then choose **Edit shape**. Drag a corner to move it, drag the small point in the middle of an edge to add a corner, and right-click a corner to remove it. **Move shape** moves the whole parcel. **Undo** (or Ctrl+Z) steps back. **Save shape** keeps the change; **Cancel** or Esc leaves it as it was. Draft parcels can be deleted here, after you confirm. |
| **Split**, **Merge** | Coming next (subdivision and consolidation). |
| **Measure** | **Distance**: click points along a line, then click the last point again to finish. **Area**: click the corners, then click the first one. Results stay on the map until you select **Clear**. Nothing is saved. |

**Snapping** pulls the corner you are placing or dragging onto the nearest corner or edge of a neighbouring parcel. Turn it off for free drawing. The slider sets how close the pointer must be, in screen pixels; the text under **Snapping** says how far that reaches on the ground at the current zoom.

**Overlap check.** While you draw or edit, eTaxMap checks the shape against its neighbours. Overlaps larger than your LGU's tolerance (1 m² unless your System Admin changed it) are shown in red, with the parcels and areas listed. Saving such a shape asks again: fix the shape (snapping usually does it), or choose **Save anyway** if the overlap is real.

**Earlier shapes.** Each time a shape is saved, the old one is kept. In **Edit shape**, tick **Show earlier shapes** to see them as dashed grey outlines. The History tab shows who changed the shape and when.

**Today:** if your LGU has no parcels yet, the map says so and links to Import Data. Developers can add fake test parcels (see the setup guide).

---

## 7. Parcels

The parcel registry as a table: PIN, barangay, lot and block, declared owner, class, mapped area, assessment status and (for Assessors and the Treasurer) tax status. The most recently changed parcels come first.

- Type in the search box to filter by PIN, owner, lot or title number.
- Use the **barangay**, **class** and **status** lists to narrow the list. Choose **Not classified** in the class list to find parcels that still need a class. Their remarks may explain more, e.g. which PIN a parcel shared in the old system.
- The first 50 parcels are shown; **Show 50 more** loads the next ones.
- Select a row (or press Enter on it) to open that parcel on the Tax Map.
- **Export** (Coming) saves the filtered list as GeoJSON, Shapefile, KML, CSV or Excel.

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
