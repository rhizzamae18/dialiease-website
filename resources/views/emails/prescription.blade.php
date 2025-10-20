<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Your Prescription</title>
</head>
<body>
    <h2>Your Prescription from CAPD Department </h2>
    
    <p>Dear {{ $patient->user->first_name }} {{ $patient->user->last_name }},</p>
    
    <p>Please find attached your prescription from your recent visit with Dr. {{ $doctor->first_name }} {{ $doctor->last_name }}.</p>
    
    <p>If you have any questions about your prescription, please contact our office at  (63) (2) 8981-0300, 8981-0400 and pro@nkti.gov.ph.</p>
    
    <p>Thank you,<br>
    DialiEase</p>
</body>
</html>