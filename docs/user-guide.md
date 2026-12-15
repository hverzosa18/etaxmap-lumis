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
| **Search box** | Type a PIN, owner, business, building, lot or title number, BPLS ID or TIN and press Enter. A whole PIN (with or without dashes) opens that parcel on the Tax Map; anything else opens the **Search** page (see below). |
| **Module bar** (navy) | Dashboard, Tax Map, Parcels, Import Data, PIN Assignment, Reports, LGU Settings |
| **Right end of the module bar** | Fiscal year, the active SMV schedule, and whether the server is reachable (**API ok**) |

### Search

The Search page lists what matches in four groups: **Parcels** (by PIN, lot, title or owner), **Owners** (by name or TIN), **Businesses** (by name, owner, BPLS ID or TIN) and **Buildings** (by name). Part of a name is enough, and a small misspelling (*Dela Crus*) still finds *Dela Cruz*; the closest matches come first.

- Choose a parcel, building or business to open its parcel on the Tax Map, on the right tab.
- Choose an owner to list their parcels on the Parcels page.
- **See all** and **Show more** list beyond the first eight.

If the module bar shows **API offline** or **API degraded**, the system can't reach its server. Tell your system administrator before you keep working.

---

## 3. Roles

Each user has one role in their LGU. The role decides what you can see and change.

| Role | Typical work |
|---|---|
| **Super Admin** | Platform staff who set up LGUs. Not tied to one LGU. |
| **System Admin** | Sets up the LGU, users, barangays, PIN format and tax rates |
| **Assessor** | Heads the assessment office: everything about parcels; approves PIN requests, FAAS and Tax Declarations |
| **Appraiser** | Prepares FAAS and valuations; records buildings, machinery and documents |
| **Tax Mapper** | Draws, splits and merges parcels; assigns PINs |
| **Encoder** | Enters parcel details, owners, buildings, machinery, businesses and documents |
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

The full list of what each role can do is in **LGU Settings → Users & roles → What each role can do** (System Admins), and in *docs/roles.md*.

### Platform administration (Super Admin)

Super admins manage LGUs at the **/admin** address, not in the main app. They sign in there with their username. On the **LGUs** page they can add an LGU (name, type, region, province, PSGC code, PIN format) or edit one. LGU staff, including System Admins, can't open this panel.

---

## 4. Setting up your LGU (System Admin)

Do this once, before anyone imports or draws parcels. Open **LGU Settings** from the module bar or from the menu under your name.

| Section | What to enter |
|---|---|
| **LGU profile** | Your income class, the name of the assessor's office, and the logo or official seal (PNG or JPEG, up to 2 MB) shown in the header. The LGU name, type, region, province and PSGC code are set by the platform administrator; ask them if one is wrong. |
| **PIN format** | The digit layout of your PINs, for example province (3), municipality or city (2), barangay (3), section (2), parcel (3). Reorder segments with the arrows and set each one's number of digits; the template at the top shows the result. Barangay, section and parcel are required. Check it against one of your existing Tax Declarations. |
| **PIN codes** | The fixed parts of each PIN: codes the whole LGU shares (for example the city code) and each barangay's own codes (barangay, and district if your format has one). The PIN generator joins them with the section and the next parcel number, so a barangay missing a code cannot get new PINs. In San Juan the second segment is labelled *municipality* but holds the district (01 or 02); you can rename it in **PIN format**. |
| **Classification codes** | Your property classes: a short code (R, C, I, A, S…), the name, and the colour used on the map. Codes must be unique. |
| **Map colours** | The colours of each assessment status and tax status on the Tax Map (the class colours are set with the classification codes). **Use default colours** brings back the originals. |
| **Tax rates** | Basic RPT (up to 2%) and SEF (up to 1%) rates, the active SMV ordinance and its effective year, machinery depreciation (at most 5% a year) and minimum residual value (at least 20%); left blank, the Local Government Code's 5% and 20% apply |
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

### Correcting a barangay outline on the map

For a small correction, a System Admin can edit an outline instead of uploading a file.

1. In **Barangays**, select **Edit outline** next to the barangay. The Tax Map opens with its outline ready to edit.
2. Drag a corner to move it, drag a midpoint to add one, or right-click a corner to remove it. To remove many corners at once, choose a distance and select **Simplify corners**; corners on a neighbouring barangay's edge are kept. Ctrl+Z undoes. Corners snap to parcels and to the neighbouring barangays.
3. Type the reason for the change and select **Save outline**.
4. If the outline overlaps a neighbouring barangay or leaves some of the barangay's parcels outside, eTaxMap shows this first. Adjust the outline, or select **Save anyway**.

The barangay's traced sections are redrawn to fit the new outline; sections drawn by hand are not changed. The outline it replaces is kept under **Earlier outlines**, where you can show it on the map or bring it back. Every change is in the audit log with its reason.

### Integrations

A System Admin can let the LGU's BPLS send its businesses to eTaxMap itself, instead of someone importing a file. In **LGU Settings → Integrations**, name a key (e.g. *City BPLS server*), choose when it expires, and **Make a key**. Copy the key at once: it is shown only then. Give it, with the integration guide (*docs/integrations/bpls.md*), to whoever runs the BPLS. The key can send businesses and do nothing else in eTaxMap. The list shows when each key was last used; **Revoke** stops one at once. A key also stops if the System Admin who made it is removed.

### Managing users

- **Add user:** enter the person's name, a username (lower-case letters, numbers, dots or dashes), email and role. eTaxMap suggests a strong initial password; it is shown **once** after saving. Give it to the person privately.
- **Change a role** with the drop-down in their row. Their access changes at once.
- **Reset password** makes a new password, shown once, and signs the person out of every device.
- **Deactivate** someone who has left. They are signed out and cannot sign in until reactivated. Their past work and audit history stay.

You cannot deactivate yourself or remove your own System Admin role, and the last active System Admin cannot be removed. This keeps your LGU from being locked out.

---

## 5. Dashboard

The Dashboard is the overview for the Assessor's office.

- **Totals:** active parcels (and how many are retired), parcels with a mapped boundary, parcels without a PIN, buildings and machines, and businesses on parcels (and how many are not on one yet).
- **Inventory by barangay:** parcels, missing PINs, missing boundaries, buildings, businesses and mapping coverage for each barangay. **By classification** opens the full report.
- **Data quality checks:** pairs of parcels that overlap by more than 1 m², parcels whose mapped area is more than 10% off the titled area, and owners whose names are nearly the same as another's (likely duplicates). Fix these before issuing Tax Declarations. The checks are counted again every ten minutes.
- **Recent activity** (System Admins and Assessors): the latest changes from the audit log, who made them and when. Select a parcel's change to open it on the map. Other roles see record counts here instead.
- **Export inventory (Excel)** downloads the inventory report (see *Reports*).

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

- **Parcels** are shown in two ways. Zoomed in to street level (zoom 17 or closer), only the parcels around what you are looking at are loaded, with their full shapes, labels and drawing tools; the number beside the layer is how many are loaded. Further out, or where there are too many parcels in view, the map shows an **overview**: the parcels come as small pre-drawn map tiles, coloured the same way. Click a parcel in the overview to see its details; zoom in further to draw or edit. Below city level (zoom 12) the map says *Zoom in to see parcels*.
- **Roads and names** lays street lines and names over the scans and the satellite image. It shows *Not set up* until your provider is configured (see the setup guide).
- **City boundary** is the edge of your city or municipality: all barangay outlines merged into one.
- **Barangay boundary** shows each barangay's outline, with its name. On your first visit the map opens framed on your barangays.
- While some outlines are only traced from parcels, a note under the layers says so. Traced outlines follow the parcels, not the legal boundary; uploading the official file replaces them.
- **Tax map sections** shows the index map divisions inside each barangay, labelled S01, S02… when you zoom in. Outlines traced from parcels are dotted (provisional); outlines drawn by hand are dashed.
- **Buildings** shows building footprints and points, coloured by type (residential brown, commercial orange, and so on), from street level (zoom 16 or closer); further out it says *Zoom in*. Point at a building to see its name and floors; click it to open its parcel on the **Buildings** tab.
- **Photos** shows a blue dot where each photo with a GPS position was taken, from zoom 16. Point at a dot to see the photo; click it to open the parcel or building it belongs to.
- **Businesses** shows a dot per business, coloured by category, from zoom 16. A dot sits at the business's GPS position from the BPLS, or else in the middle of its building or parcel. Paler, dashed dots have an expired permit; closed businesses are not shown. Click a dot to open its parcel on the **Businesses** tab.

**Base map:** choose **Street** (OpenStreetMap), **Satellite** or **None**. Satellite is available once the imagery provider is configured; until then the button is greyed out.

**Scanned maps.** Old cadastral or tax maps scanned and placed on the map (see *Scanned maps* in section 8) are listed under **Scanned maps**. Tick one to show it under the parcels, and drag its slider to make it more or less see-through, so you can compare the old drawing with today's parcels.

### Colour by

- **Class:** colour by classification (Residential, Commercial and so on). Parcels not classified yet, such as those brought over from the old GIS app, are grey.
- **Assessment:** Assessed, For appraisal, Unassessed, Draft.
- **Tax status:** Paid, Unpaid, Delinquent. Shown only to Assessors and the Treasurer.

The legend in the bottom-left corner explains the colours, with the number of parcels of each kind among those loaded. A dashed outline means a **draft** parcel that has no PIN yet. A System Admin can change the colours in **LGU Settings → Map colours**.

### Selecting a parcel

Select a parcel on the map to open its details on the right:

| Tab | Contents |
|---|---|
| **Info** | Barangay, section, lot and block, survey and title numbers, declared owner, classification, titled area, mapped area and how far they differ, remarks, version and when it last changed, and the parcel's photos |
| **Buildings** | The buildings on the parcel, with their photos (see *Buildings and photos* below) |
| **History** | Every change to the parcel, newest first: who made it, when, and each field's old and new value (owners and barangays by name). **Show older changes** goes further back. Changes to tax status appear only for Assessors and the Treasurer. |
| **Machinery** | The parcel's machinery and each machine's depreciated value (see *Machinery* below) |
| **Businesses** | The businesses operating on the parcel (see *Businesses* below) |
| **Documents** | Titles, tax declarations, deeds and plans about the parcel (see *Documents* below) |
| **FAAS/TD** | Valuation and Tax Declaration (**Coming**, computed from your approved SMV schedule) |

The mapped area is computed by the system from the parcel's shape. When it differs from the titled area by more than your LGU's tolerance (10% unless your System Admin changes it under **LGU Settings → Tax rates**), the parcel shows **Check area** and the Info tab explains the difference.

### Editing a parcel's details

Encoders, Tax Mappers and Assessors see **Edit parcel** below the details. You can change the barangay, lot, block, survey and title numbers, declared owner, classification, titled area, assessment status and remarks.

- **Declared owner:** type part of the name; spelling mistakes are fine. Choose a match, or **Add as new owner** if the person or company is not listed yet. Check the matches first, to avoid entering the same owner twice.
- **PIN:** only an Assessor can type or change a PIN here. Everyone else gives PINs on the **PIN Assignment** screen. A PIN must follow your LGU's format, and no two parcels can share one.
- **Assessed** status is set when a FAAS is approved, not by hand.
- Problems are shown under the field to fix. Nothing is saved until every field is right.
- **If someone else saved the same parcel while you were editing,** your changes are not saved, so theirs are not overwritten. Choose **Load their version** and make your change again.

Every save is recorded with your name and the time. To change a parcel's shape, use **Edit shape** in the drawing tools (below).

**Retired parcels.** A parcel replaced by a split or merge stays on record with its PIN, marked **Retired**, with links to the parcels that replaced it. It is read-only and no longer on the map. Parcels made by a split or merge link back to where they came from.

**Retiring a parcel on its own.** A parcel that should not be on the map, such as a duplicate, one recorded in error or land taken by a road, is retired, not deleted. Only Assessors can do this.

1. Select the parcel and choose **Retire** at the bottom of the panel.
2. Give the reason (pick one of the suggestions or type your own) and select **Retire parcel**.

The parcel leaves the map but keeps its record, history and PIN, and the PIN is never given out again. The panel shows when, by whom and why it was retired, and the change is in the audit log. To undo it, open the parcel from **PIN Assignment → Retired PINs** and choose **Restore parcel**. If other parcels have been drawn over its shape since, you are asked to confirm first. Parcels replaced by a split or merge cannot be restored this way. Only draft parcels (no PIN yet) can be deleted outright, with **Delete parcel** under **Edit shape**.

### Buildings and photos

The **Buildings** tab lists the parcel's buildings: name and type, floors, floor area, year built, structure and condition, and its footprint area. Encoders, Tax Mappers, Appraisers and Assessors can add and change them; everyone else can see them.

1. Choose **Add building**, pick its type and fill in what you know. Only the type is required. Select **Add building**.
2. Put it on the map with **Draw footprint** (click its corners; they snap to the parcel's edges; click the first corner to finish) or **Place point** (one click where it stands), then **Save**. A building can be either, not both. **Remove from map** keeps the building but takes away its shape.
3. If a footprint goes past the parcel's edge by more than 1 m², or a point is outside the parcel, the building shows a yellow warning. It is still saved: check whether the building or the parcel is drawn wrong.

**Edit** changes the details; **Remove** deletes the building and its photos. When a parcel is split or merged, its buildings move to the new parcel each one stands on. A draft parcel with buildings cannot be deleted until they are removed.

**Photos.** **Photos** under a building, or **Parcel photos** on the Info tab, shows the thumbnails. **Add photos** takes several JPEG, PNG or WebP photos at once, up to 20 MB each and 50 per building or parcel. Each is turned upright, scaled down to at most 2560 pixels, and given a thumbnail; it shows *Processing…* for a few seconds. When the camera recorded when and where it was taken, the photo keeps that time and position (photos with a GPS position have a small blue dot), and **Show where taken** flies the map there. The stored copy has no camera data of its own. Select a thumbnail to see it larger, add a caption, step through with the arrow keys, or **Remove** it. Retired parcels and their buildings take no new photos.

### Machinery

The **Machinery** tab lists the parcel's machines with each one's depreciated value, and their total. Select a machine to see its details and how its value is worked out, year by year. Encoders, Tax Mappers, Appraisers and Assessors can add and change machinery; everyone else can see it.

**Add machine** asks for its name, type and acquisition cost; everything else is optional. Choose **In building** for a machine inside one of the parcel's buildings. Add when it was **acquired** and **first operated**: depreciation counts whole years of use from the date first operated (or acquired, if never operated).

**How the value is worked out.** The original cost is the acquisition cost plus freight, installation and other costs such as insurance and duties. Each year of use takes off 5% of it, until 20% is left, where it stays while the machine is in use: the limits of the Local Government Code (RA 7160, sec. 225). Your System Admin can set a slower rate or a higher minimum under **LGU Settings → Tax rates**, never beyond those limits. When a parcel is split or merged, machinery in a building moves with the building and the rest goes to the first new parcel. A draft parcel with machinery cannot be deleted until it is removed.

### Businesses

The **Businesses** tab lists the businesses on the parcel: name, line of business, owner, TIN, address, BPLS ID, permit, employees, capital, gross sales, and where the record came from. Select one for its details. Encoders, Tax Mappers and Assessors can change them; everyone else can see them.

Most businesses come from your business permit office's system (the **BPLS**), by a file import (**Parcels → Import businesses**) or by the BPLS sending them itself (see *Integrations* in section 4). Each is placed on its parcel by its PIN, or else by its GPS position. The rest are kept without a parcel:

- **Link from the BPLS** on a parcel's Businesses tab lists businesses not on any parcel yet (the number beside it). Search by name, owner, address or BPLS ID and choose **On this parcel**. A business linked by hand stays there on later imports, unless the BPLS sends a PIN or position for it.
- **Not on this parcel** takes a business off a parcel it was wrongly matched to.
- **Add business** records one by hand, such as one the BPLS does not have yet.

Correct BPLS businesses in the BPLS too: the next import or sync brings its values back. **Remove** deletes a business here only; one still in the BPLS comes back with the next import. When a parcel is split or merged, its businesses move to the new parcel they stand on.

### Documents

The **Documents** tab keeps the parcel's papers as files: titles, tax declarations, deeds, survey plans, technical descriptions, court orders and certifications. Select one to open it (PDFs and pictures open in the browser; Word and Excel files download).

- **Add document** (Encoders, Tax Mappers, Appraisers and Assessors): choose the file (PDF, picture, Word, Excel or OpenDocument, up to 25 MB), its kind and title, and optionally its reference number, date issued and remarks. Up to 100 documents per parcel.
- **Edit** corrects the description; to replace the file, add the new one and remove the old.
- A parcel made by a split or merge also lists the documents of the parcel(s) it came from, such as the mother lot's title, under *From the parcels this one came from*.

### Printing the map

**Print** (top right of the map) makes a PDF map sheet of the area on screen:

1. Move and zoom the map to the area to print.
2. Choose **Print**, then the **paper** (A3, A4, long bond or letter), **orientation** and **scale**. *Fit the area on screen* picks the standard scale (1:500, 1:1,000, 1:2,500 and so on) at which everything on screen fits the sheet; or choose one yourself. Give the sheet a title if you like.
3. Choose **Print to PDF**. After a few seconds the PDF is saved to your computer.

The sheet has the parcels coloured as on the map (by class, assessment or, for Assessors and the Treasurer, tax status), parcel numbers where they fit, barangay boundaries and names, tax map sections, and a title block with your LGU's name and logo, the scale, a north arrow, a scale bar, the legend with counts, the date and who printed it. **Print the PDF at actual size (100%)**, not "fit to page", or the scale will not be true. The sheet is for tax mapping and reference only; it is not a survey plan.

### Low-bandwidth mode

On a slow connection, turn on **Low-bandwidth mode**. The map then asks for simpler parcel shapes (still accurate to a couple of screen pixels), and hides parcel labels, the base map, scanned maps and the roads layer. Editing a parcel always uses its full shape. The setting is remembered on this computer or tablet. Parcel numbers (the last three digits of the PIN) appear on each parcel when you zoom in very close, when low-bandwidth mode is off.

### Drawing tools

Tax Mappers and Assessors can draw and edit shapes. Everyone can select parcels and measure.

| Tool | Use |
|---|---|
| **Select** | Pick a parcel to see its details. |
| **Draw parcel** | Click on the map to place each corner, then click the first corner to finish. Adjust corners if needed, check the barangay, and select **Save as draft**. The barangay is filled in from the barangay outline the shape lies in. The lot number and class are optional, and the PIN is given later in PIN Assignment. |
| **Edit shape** | Select a parcel, then choose **Edit shape**. Drag a corner to move it, drag the small point in the middle of an edge to add a corner, and right-click a corner to remove it. **Simplify corners** removes, in one step, the corners that lie within the chosen distance (0.25 to 5 m) of the outline; corners on a neighbouring parcel's edge are kept, and the card says how many were removed and how much the area changed. **Move shape** moves the whole parcel. **Undo** (or Ctrl+Z) steps back. **Save shape** keeps the change; **Cancel** or Esc leaves it as it was. Draft parcels can be deleted here, after you confirm. |
| **Split** | Subdivision. Select a parcel, then choose **Split**. Draw a line across it: click outside the parcel, click across it, and click the last point again to finish. Draw more lines for more pieces. The card shows each piece's area and the map shows them in colours. **Remove last line** (or Ctrl+Z) takes a line back. **Split into…** asks you to confirm, then saves the pieces as draft parcels without PINs. They keep the parcel's barangay, section, class and owner. The parcel itself is retired and its PIN is never given out again. |
| **Merge** | Consolidation. Choose **Merge**, then click neighbouring parcels in one barangay; click a parcel again to take it out (the selected parcel is added first). The card shows the merged area. Small gaps under half a metre between the parcels are closed; parcels further apart cannot be merged. **Merge** saves one draft parcel without a PIN, with the largest parcel's details; the owner and block carry over only if all the parcels share them. The merged parcels are retired. |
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
- **Export** saves the parcels matching your filters as a file (see below).
- **Import machinery** (Encoders, Tax Mappers, Appraisers and Assessors) adds many machines at once (see below).
- **Import businesses** (Encoders, Tax Mappers and Assessors) brings in an export of your BPLS (see below).

### Importing businesses from the BPLS

1. Ask your business permit office for an export of its businesses as CSV or Excel, or choose **Import businesses → Download the template** to see the columns read.
2. Each row needs the **business ID** the BPLS gives the business (its permanent account number, not the yearly permit number) and the **business name**. Optional: owner, TIN, line of business, category, address, permit number and year, status, employees, capital, gross sales, date registered, remarks, **PIN**, and **latitude and longitude**. Common BPLS column names (e.g. *Business Account No*, *Trade Name*, *Nature of Business*, *Gross Receipts*) are recognised. Status *Renewed*, *New* and *Issued* count as active; *Retired* and *Cancelled* as closed.
3. Choose the file. Every row is checked, and the screen shows how many businesses are new, updated and unchanged, how many were placed on a parcel, and which ones no parcel was found for.
4. Fix any rows listed in the file and choose it again, then **Import**. All rows are saved, or none. Import the BPLS's latest export whenever you like: businesses already on record are updated, not added twice.

### Importing machinery

1. Choose **Import machinery**, then **Download the template**: a CSV with the columns the import reads and one example row. Fill it in with a spreadsheet program, one machine per row, or use your own file with the same column names. Excel (.xlsx) and OpenDocument (.ods) files work too; only their first sheet is read.
2. Each row needs the parcel's **PIN**, a **name** and the **acquisition cost**. **Building** is the name of a building already on that parcel. **Type**, **Condition** and **Status** take the words shown in the forms (e.g. *Power*, *Good*, *In use*); a blank type is *Other*. Costs may have commas and ₱. Write dates as 2019-05-31 or 05/31/2019.
3. Choose the file. Every row is checked: a PIN not found, a cost that is not a number, a date that cannot be read, a building not on that parcel. Fix the rows listed in the file and choose it again. Columns the import does not know are named, and left out.
4. When all rows are right, choose **Import**. All rows are saved together, or none are. Up to 5,000 rows at a time.

### Exporting parcels

1. Filter the list to the parcels you want (or none for all of them), then choose **Export**.
2. Pick a format:
   - **GeoJSON**: shapes and details, for web maps and QGIS.
   - **Shapefile (zip)**: for QGIS, ArcGIS and most GIS software; coordinates in longitude and latitude (WGS 84).
   - **KML**: for Google Earth. Holds only parcels that have a shape.
   - **CSV** or **Excel**: the details as a table, with each shape as text, for spreadsheets.
3. Choose **Export**. The file is prepared in the background, usually in a few seconds; the dialog lists your recent exports and shows **Download** when it is ready. You can close the dialog and come back.

Each file has the PIN, barangay, section, lot, block, survey and title numbers, owner, class, assessment status, areas, remarks and the date last changed. Tax status is included only for Assessors and the Treasurer. Exports are kept for **7 days** and then deleted; only you can see and download your own.

---

## 8. Import Data

Brings your existing tax map and records into the system. Only System Admins and Tax Mappers can import. Each file is read and checked first; **nothing is saved to your parcels until you choose Import**.

**What you can import**

| File | What it brings in |
|---|---|
| Zipped Shapefile (.zip with .shp, .shx, .dbf and ideally .prj), GeoJSON, KML/KMZ, GeoPackage | Parcel shapes, with their PIN, lot no., owner and other details from the attribute columns |
| DXF or DWG drawing (CAD) | Parcel shapes from closed lines. Choose which CAD layers hold the lots; text written inside a lot (such as "LOT 5") comes in as the column *Label inside* |
| CSV, Excel (.xlsx), OpenDocument (.ods) | Details only (owner, title no., lot no., area and so on) for parcels **already on the map**, found by PIN or by lot no. |

Files can be up to 200 MB.

**Steps**

1. **Upload.** Drop the file on the Import Data page, or click to choose it. A CAD drawing never says its coordinate system, and an old Shapefile may have no .prj file: choose it from the list (PRS92 zones 1 to 5, Luzon 1911 zones 1 to 5, WGS 84 / UTM, or plain longitude and latitude). Metro Manila maps are usually **PRS92 zone 3**. GeoJSON and KML are always longitude and latitude. The file is read in the background; you can leave the page.
2. **Choose columns.** Each parcel field shows the column the system guessed from its name, with sample values. Change any that are wrong, or set *not imported*. For a CAD file or a workbook with several sheets, tick the layers or sheets to import. For shapes, choose what happens when a PIN is already on the map: skip the row, or replace that parcel's shape and details (the old shape is kept in its history). For a spreadsheet, choose whether to find parcels by PIN or by lot no.; map a barangay column too when the same lot no. appears in more than one barangay.
3. **Check rows.** Every row is checked. The results show how many rows are new, will update a parcel, have warnings, have errors, or are skipped.
   - **Errors** (left out): no closed shape, a shape outside every barangay or outside the Philippines, a shape already on the map, an unknown barangay, or a spreadsheet row whose parcel cannot be found.
   - **Warnings** (imported as they are): a PIN that does not fit your format or does not match the barangay's code (the PIN is left out and can be given later on PIN Assignment), a repeated PIN in the file, an unknown class, a mapped area that differs from the titled area, or shapes that overlap.
   - **Skipped**: PINs already on the map (unless you chose to replace them), the same shape twice in a file, spreadsheet rows that change nothing, and loose lines and text in a CAD drawing.
   The **review map** shows the shapes coloured by result; click a shape to find its row. **Download report (CSV)** gives every row with its notes, to fix in the source file. Change the columns and choose **Check again** as often as you need.
4. **Import.** Choose **Import** and confirm. The rows are saved in one step: if anything fails, nothing is saved. New parcels start as **drafts**; owners are matched by name or added. Afterwards, *See the new parcels* opens the Parcels list filtered to this import, and PIN Assignment gives PINs to the ones without.

An import that has not been imported yet can be deleted with its file. Every change an import makes is recorded in the parcels' change history under your name.

### Scanned maps

At the bottom of the Import Data page you can place scanned paper maps (old tax maps, cadastral sheets) on the Tax Map, to compare them with the parcels.

1. The scan must be **georeferenced**: a GeoTIFF, or a zip holding the image (TIFF, JPEG or PNG) with its world file (.tfw, .jgw, .pgw or .wld) or .aux.xml. Georeference it first in QGIS (Raster → Georeferencer) if it is a plain picture. Up to 200 MB.
2. Give it a name and, if the file does not say its coordinate system (a world file never does), choose it, as for imports (Metro Manila is usually **PRS92 zone 3**).
3. Choose **Upload**. The scan is cut into map tiles in the background; when it says **Ready**, **View on map** opens the Tax Map on it.

You can rename or remove a scan. Everyone who can see the Tax Map sees the scans; only System Admins and Tax Mappers can add or remove them.

---

## 9. PIN Assignment

Gives parcels their Property Index Number (PIN). Tax Mappers and Assessors use it. The top of the page shows your LGU's PIN layout, for example `PPP-MM-BBB-SS-NNN`: province or city, municipality or district, barangay, section, and parcel number.

**Needs a PIN** lists parcels without one: drawn parcels and those made by a split or merge. Filter by barangay and section.

- Each row shows the **suggested PIN**: the barangay's codes, the parcel's section, and the next number in that section. Select **Assign** to give it. Tick several rows and choose **Assign suggested PINs** to do many at once (up to 200).
- Numbers are handed out one at a time, so two people assigning at once never get the same one. A number once used, even by a retired parcel, is never given out again.
- If a row says *Cannot make a PIN yet*, it says what is missing: the parcel has no section (set it in **Edit parcel**, or draw the section's outline), or the barangay has no code (ask your System Admin to fill in **LGU Settings → PIN codes**).
- **Other PIN…** lets you enter a specific PIN, for example to match an existing Tax Declaration, with a reason. A Tax Mapper's request goes to an Assessor; an Assessor's own PIN is set at once. The PIN must follow the format, match the parcel's barangay, and never have been used.

**Requests** lists PINs typed by hand. Assessors **Approve** (which sets the PIN) or **Reject** them, with a note; a rejection needs one so the requester knows what to fix. The tab shows how many are waiting.

**Retired PINs** lists parcels replaced by a split or merge, with the parcels that replaced them, and parcels retired on their own, with the reason. Select a parcel to open it on the map.

**Sections** lists the tax map sections (index map divisions) of each barangay, with how many parcels each has and how many still lack a PIN.

- **Trace from parcels** creates the sections your parcels' section numbers name and draws provisional outlines for them.
- **Add section** adds one by number and opens the map to draw its outline. **Draw outline** / **Edit outline** opens the outline on the Tax Map; saving it makes it a drawn outline, which tracing again never changes.
- A drawn parcel takes the section its outline lies in.
- **Remove** is offered only for sections without parcels.

---

## 10. Reports

- **Parcel inventory by barangay:** active parcels per barangay and classification (only classes that have parcels are shown; parcels not classified yet are *Unclassified*), how many are mapped and have no PIN, the mapped area in hectares, and the buildings and open businesses on them, with a total row. **Export to Excel** downloads the same table, with the titled area too, as a workbook named after your LGU and the date.
- **Coming:** assessment roll by barangay, tax mapping progress, delinquency list from the Treasurer's system, and DILG/DICT exports.

---

## 11. Getting help

- **A screen says API offline:** the server can't be reached. Contact your system administrator.
- **A button says it isn't connected yet:** that feature is still being built. Nothing was saved.
- **You see data that isn't your LGU's:** stop and report it to your system administrator at once. This must never happen.

Report problems to your system administrator with the screen name, what you did, and what you expected to happen.
