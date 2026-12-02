# Biometric-Only Approvals & Automated Dispute Filing - Detailed Plan

## Biometric-Only Approvals
Biometric-only approvals require a registered passkey for sensitive actions, even if PIN or email MFA exists. This reduces reliance on shared secrets and improves security for high-risk transactions. Admins/officers can configure per-user or per-institution policies, and Telegram can alert on failed attempts or policy changes. The UI should clearly indicate when biometric-only is enforced and guide users to register a passkey if missing.

## Automated Dispute Filing
Automated dispute filing lets users submit disputes directly from transaction details. The system auto-creates a dispute record with transaction metadata, notifies admins and Telegram, and tracks resolution. Admins can configure auto-escalation rules, SLAs, and notifications. Users see status updates and can add notes/attachments.

## Implementation Plan
1. Add `biometric_only` flag to user/security settings and institution defaults.
2. Enforce in SecurityGate and login MFA flows; block non-biometric methods when enabled.
3. Create dispute service to auto-generate records and notify admins/Telegram.
4. Build admin UI for dispute management and configuration.
5. Add user-facing dispute status tracking and attachments.
6. Implement audit logging and configurable rules.
```
filePath">
C:\Users\USER\Downloads\frontfield-remodel pinelas fcu\BIOMETRIC_DISPUTE_PLAN.md