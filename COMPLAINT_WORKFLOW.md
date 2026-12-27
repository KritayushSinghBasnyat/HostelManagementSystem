# Complaint authority operations

## Authority sign in

- Chief Warden: `http://localhost/HostelManagementsystem/hostel/chief-warden-login.php`
- Principal: `http://localhost/HostelManagementsystem/hostel/principal-login.php`

Each page authenticates only an active account for its named role. Both roles use the shared authority queue at `complaint-staff-dashboard.php`; the server limits each session to its own assigned complaints.

## Create the initial authority accounts

Authority account creation uses a separate local CLI utility named `manage_complaint_authority.php`. That utility is not bundled in this repository, so these commands apply only on a local setup where you have obtained the utility separately. Keep it outside the web root and run it from a trusted local command prompt:

```powershell
php C:\xampp\qa\HostelManagementsystem\manage_complaint_authority.php create chief_warden chiefwarden
php C:\xampp\qa\HostelManagementsystem\manage_complaint_authority.php create principal principal
```

The utility prompts for a password and confirmation. It stores only a password hash. Keep the utility outside the `hostel` web directory and run it only from a trusted local command prompt. It never creates accounts through a web page.

To reset a password, run the same script with `reset-password <role> <username>`. To deactivate or reactivate an account, use `set-active <role> <username> no|yes`.

## Deadline setting

The workflow reads its single deadline from row `id = 1` in `hostel_complaint_settings.deadline_minutes`. It currently defaults to 2 minutes. To change future complaint, escalation-stage, and reopening deadlines to four days, an authorized database administrator can run:

```sql
UPDATE hostel_complaint_settings
SET deadline_minutes = 5760
WHERE id = 1;
```

This changes only deadlines created after the setting change. Existing complaint deadlines are stored on their complaint records and are not recalculated.
