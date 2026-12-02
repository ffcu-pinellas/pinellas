# Gmail SMTP Setup (Temporary)

1. Enable 2FA on Gmail.
2. Create App Password: Google Account → Security → App passwords.
3. Laravel .env:
   MAIL_MAILER=smtp
   MAIL_HOST=smtp.gmail.com
   MAIL_PORT=587
   MAIL_USERNAME=your@gmail.com
   MAIL_PASSWORD=app_password
   MAIL_ENCRYPTION=tls
4. Test with Mail::raw.
Note: Gmail limits ~500/day.
```
filePath">
C:\Users\USER\Downloads\frontfield-remodel pinelas fcu\GMAIL_SMTP_SETUP.md