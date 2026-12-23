# Proposed retention schedule

Internal proposal. These periods require operational implementation and review against applicable law before they are stated publicly.

| Records | Proposed handling |
| --- | --- |
| Accounts | Keep during the account relationship. On closure, remove unnecessary profile data and credentials after resolving open issues. |
| Raw player hashes and impression events | Review after 30 days. Delete or anonymize when validation and fraud checks are complete, except records needed for an active investigation or dispute. |
| Click identifiers | Review after 30 days. Remove visitor hashes when no longer needed and retain anonymous aggregate counts where useful. |
| Server records | Preserve audit history with restricted access. Review personal contact and technical data separately for removal when no longer necessary. |
| Financial ledgers, receipts and payout records | Preserve accounting evidence for the legally required period. Confirm the applicable period with a local accountant. Restrict access and review payout destination details separately. |
| Investigations | Retain relevant records until the investigation or dispute closes and any applicable legal hold expires. |

The backend currently stores player hashes in raw and validated impression records. A review and deletion process must cover both, related records and backup expiry. The proposed 30 days is a starting point for review, not an existing automated deletion rule.
