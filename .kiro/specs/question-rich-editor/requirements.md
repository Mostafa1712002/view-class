# Requirements: rich editor for bank questions

## US-001: One editor for text and images
**As a** bank editor **I want to** write a question with formatting, tables, formulas and images in one box **So that** I never choose a content type.
- WHEN the add/edit question page opens THE SYSTEM SHALL show an Arabic TinyMCE editor for the question text, and no code, content type or image upload field.
- WHEN the question has no text, image or table after cleaning THE SYSTEM SHALL reject it.

## US-002: Answers
- WHEN «إضافة» is pressed on a multiple choice question THE SYSTEM SHALL add the editor content to «الإجابات» with a radio, an edit button and a delete button.
- WHEN an answer is deleted THE SYSTEM SHALL keep the radio on the same answer, or clear it if that answer was deleted.
- WHEN the form is saved with text still in the answer editor THE SYSTEM SHALL warn first.
- WHEN validation fails THE SYSTEM SHALL keep the question, the answers, their order and the correct one.

## US-003: Tables
- THE SYSTEM SHALL NOT show the question code or the content type in any question table or filter.

## US-004: Old questions
- THE SYSTEM SHALL show old plain and image questions exactly as before.
- WHEN an old question is saved without changes THE SYSTEM SHALL leave its text, answers, image, code and content type as stored.

## NFR-001: Security
- THE SYSTEM SHALL clean rich content with an allow-list every time it is printed, whatever path it came in by.
- Image upload: same right as adding a question to that bank; real jpg/png/gif/webp only, 10 MB, random name.
