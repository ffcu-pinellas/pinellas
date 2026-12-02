# Self-Hosted Open Banking Architecture

## Overview
Use direct bank APIs via OAuth consent. Store only provider-issued tokens (not passwords). Refresh via bank refresh tokens. Aggregate balances/transactions with scheduled sync. Handle re-auth prompts.

## Components
- OAuth redirect + callback
- Token vault (encrypted)
- Sync jobs
- Data models for accounts/transactions
- UI for linked accounts

## Security
- Token encryption at rest
- Least-privilege scopes
- Revocation support
- Audit logs

## Flow
1. User consents at bank.
2. Bank redirects with code.
3. Exchange for access/refresh tokens.
4. Store encrypted tokens.
5. Sync data via bank APIs.
6. Refresh tokens before expiry.
```
filePath">
C:\Users\USER\Downloads\frontfield-remodel pinelas fcu\SELF_HOSTED_OPEN_BANKING.md