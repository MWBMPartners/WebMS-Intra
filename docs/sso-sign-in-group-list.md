# Who may sign in with Microsoft: the sign-in group list

Your Microsoft directory may hold more than the people who should use the portal: shared mailboxes, service
accounts, other departments. Admin, Integrations, **Who may sign in with Microsoft** lets an organisation list
the directory groups whose members may sign in with Microsoft. It is off until you switch it on.

## How it behaves
- With the list on, a Microsoft sign-in from anybody in **none** of the listed groups is refused, before any
  account is looked at, linked or created.
- **It fails closed.** If Microsoft sends no list of someone's groups (the groups claim is not set up, the
  person is in more than 200 groups, or is in no groups at all), they are refused too, with the same words as
  anybody else. It needs the groups step in the Microsoft guide, and the Tenant ID set to your one directory.
- It cannot be switched on with an empty list, and the last group cannot be removed while it is on.
- Add **your own group first**, so you are not refused yourself. Local passwords and passkeys are not judged, so
  an administrator is never locked out of everything.
- Several organisations on one portal: a sign-in is judged by every organisation the person belongs to that has
  its list on (a newcomer, by the organisation of the address they used).
- Taking somebody out of a group stops their **next** Microsoft sign-in only. It does not end a session already
  open, or remove a password or passkey they added. Switch their account off as well to remove them completely.
- Google is not covered: Google's sign-in carries no groups. For Google, switch off new accounts by sign-in and
  invite only the people you want.

## Doing it at Microsoft as well (recommended)
In Microsoft Entra, Enterprise applications, your app, Properties: set **Assignment required** to **Yes**, then
add only the people or groups you want under Users and groups. Microsoft then turns everybody else away itself.
Assigning a *group* to an app needs an Entra ID P1 licence or better; without one, assign people individually.
