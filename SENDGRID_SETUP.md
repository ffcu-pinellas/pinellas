# SendGrid Single-Sender Setup

1. Create SendGrid account.
2. Settings → Sender Authentication → Single Sender Verification.
3. Add sender email (your onrender address).
4. Verify via email link.
5. Create API key (Mail Send).
6. Set Laravel MAIL_MAILER=smtp, MAIL_HOST=smtp.sendgrid.net, MAIL_PORT=587, MAIL_USERNAME=apikey, MAIL_PASSWORD=<api key>, MAIL_ENCRYPTION=tls.
7. Test with `php artisan tinker` Mail::raw.
```
filePath">
C:\Users\USER\Downloads\frontfield-remodel pinelas fcu\SENDGRID_SETUP.md