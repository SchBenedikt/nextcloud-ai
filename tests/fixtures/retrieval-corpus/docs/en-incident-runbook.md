# Incident Response Runbook (Excerpt)

Scope: production services behind the edge gateway. Owners rotate monthly;
current owner is listed in the team directory. This runbook is reviewed
every quarter and after each Sev-1 incident.

## Error code ERR-5041

ERR-5041 means the gateway timed out waiting for the upstream service.
First check whether the upstream health endpoint responds within 500 ms.
If the health check passes but requests still fail, look for a cache
stampede on the shared session store before restarting anything.

## Escalation path

1. Acknowledge the alert in the incident channel within five minutes.
2. If the error rate exceeds two percent for ten minutes, fail over to
   the secondary cluster using the documented runbook switch.
3. Keep a blameless postmortem scheduled within two business days.

## Rollback window

Deployments happen only inside the daily rollback window between
03:00 and 04:30 UTC. Outside this window, changes require a second
approver and an explicit change ticket. Never extend the window to fix
a release; roll back instead.

## Contacts

Primary: platform-oncall@example.invalid. Secondary: sre-lead@example.invalid.
