# Firebase Phone Auth Setup Guide

ManasFresh verifies Firebase ID tokens server-side using Google's public x509 certificates and `firebase/php-jwt`. **No Firebase private key or service account JSON is ever stored on the server.**

1. **Create a Firebase Project** in the Firebase Console and register a Web App.
2. **Copy only public Web keys** into Admin → Settings → OTP:
   - `firebase_web_api_key`
   - `firebase_auth_domain`
   - `firebase_project_id`
   - `firebase_app_id`
3. **Authorized Domains**: Add your exact production hostname (and `localhost` for testing) under *Authentication → Settings → Authorized domains*.
4. **Enable Phone Sign-in**: Under *Authentication → Sign-in method*, enable **Phone**.
5. **SMS Region Policy (India only)**: Under *Authentication → Settings → SMS region policy*, switch to **Allow** and select **India (+91)** only.
6. **App Check**: Enable Firebase App Check (reCAPTCHA Enterprise or reCAPTCHA v3) to protect OTP endpoints from automated abuse.
7. **Test Phone Numbers**: Add test numbers (e.g. `+919999999999`) under *Phone → Phone numbers for testing* for QA without consuming SMS quota.
8. **SMS Pumping Protection**: Monitor Firebase Authentication usage alerts and set daily SMS spending caps to prevent SMS toll-fraud/pumping attacks.
