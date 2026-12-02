# Requirements: certificate layout options (Trello FxImkV25 «تعديلات في صفحة الشهادات»)

Client (Mohamed Farouk) attached 9 sample certificates and asked for options for where names and logos go.

- WHEN an admin edits a certificate template THE SYSTEM SHALL let them pick one of 4 preset layouts matching the samples (classic, side banner, official/ministry header, floral).
- WHEN an admin drags an element on the live preview or edits x/y/width/size/colour/alignment THE SYSTEM SHALL save that position for the template.
- Elements: header text, title, intro, recipient (with prefix e.g. «للأستاذ /»), body lines, closing, school name, date, up to 5 signatories (title + name with {manager}/{agent}/{complex_manager}/{signer_name} placeholders), school logo, platform logo, extra logo (e.g. ministry), signature image, stamp.
- WHEN the admin clicks «معاينة PDF» THE SYSTEM SHALL render the unsaved form as a sample PDF without creating DB rows.
- WHEN a template has no layout THE SYSTEM SHALL render exactly as before (back-compat).
- Arabic text in the PDF SHALL be shaped correctly (mPDF + XB Riyaz).
