<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Prescription - {{ $prescription->patient->user->full_name ?? $prescription->patient->user->first_name . ' ' . $prescription->patient->user->last_name }}</title>
    <style>
        body {
            font-family: Arial, sans-serif;
            font-size: 12px;
            line-height: 1.4;
            color: #000000;
            margin: 0;
            padding: 20px;
        }
        .header {
            text-align: center;
            margin-bottom: 20px;
            padding-bottom: 10px;
        }
        .header h1 {
            margin: 0;
            font-size: 18px;
            font-weight: bold;
        }
        .header h2 {
            margin: 5px 0;
            font-size: 14px;
        }
        .patient-info {
            margin-bottom: 15px;
        }
        .patient-info table {
            width: 100%;
            border-collapse: collapse;
        }
        .patient-info td {
            padding: 3px;
            vertical-align: top;
        }
        .patient-info .label {
            font-weight: bold;
        }
        .medication-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 15px;
        }
        .medication-table th,
        .medication-table td {
            border: 1px solid #000;
            padding: 5px;
            text-align: left;
        }
        .medication-table th {
            background-color: #f0f0f0;
            font-weight: bold;
        }
        .pd-section {
            margin-bottom: 15px;
        }
        .pd-section h3 {
            margin: 10px 0 5px 0;
            font-size: 13px;
            font-weight: bold;
        }
        .footer {
            margin-top: 30px;
        }
        .doctor-info {
            margin-top: 50px;
            text-align: right;
        }
        .doctor-signature {
            border-top: 1px solid #000;
            width: 300px;
            margin-left: auto;
            text-align: center;
            padding-top: 5px;
            margin-top: 60px;
        }
        .signature-image {
            max-width: 200px;
            max-height: 80px;
            margin-bottom: 10px;
        }
        .additional-instructions {
            margin: 15px 0;
            padding: 10px;
            border: 1px solid #000;
        }
        .page-break {
            page-break-before: always;
        }
        .signature-container {
            text-align: center;
            margin-bottom: 20px;
        }
    </style>
</head>
<body>
    <div class="header">
        <h1>NATIONAL KIDNEY AND TRANSPLANT INSTITUTE</h1>
        <h2>Department of Adult Nephrology</h2>
        <h2>OUT PATIENT PRESCRIPTION</h2>
    </div>

    <div class="patient-info">
        <table>
            <tr>
                <td class="label" style="width: 200px;">Patient:</td>
                <td style="width: 300px;"><strong>{{ strtoupper($prescription->patient->user->last_name) }}, {{ strtoupper($prescription->patient->user->first_name) }} {{ strtoupper($prescription->patient->user->middle_name ?? '') }}</strong></td>
                <td class="label" style="width: 100px;">Hospital #:</td>
                <td><strong>{{ $prescription->patient->hospitalNumber ?? 'N/A' }}</strong></td>
            </tr>
            <tr>    
                <td class="label">Birthdate:</td>
                <td>{{ \Carbon\Carbon::parse($prescription->patient->user->date_of_birth)->format('Y-m-d') }}</td>
                <td class="label">Sex:</td>
                <td>{{ strtoupper($prescription->patient->user->gender) }}</td>
            </tr>
            <tr>
                <td class="label">Date:</td>
                <td>{{ \Carbon\Carbon::parse($prescription->created_at)->format('F d, Y') }}</td>
            </tr>
            <tr>
                <td class="label">Prescribing Doctor:</td>
                <td colspan="3">
                    @php
                        $currentDoctor = $doctor ?? $prescription->doctor;
                        $doctorName = ($currentDoctor->first_name ?? '') . ' ' . ($currentDoctor->last_name ?? '');
                    @endphp
                    Dr. {{ $doctorName }}
                </td>
            </tr>
        </table>
    </div>

    <h3>Medications Prescribed:</h3>
    <table class="medication-table">
        <thead>
            <tr>
                <th>Medication</th>
                <th>Dosage</th>
                <th>Frequency</th>
                <th>Duration</th>
                <th>Instructions</th>
            </tr>
        </thead>
        <tbody>
            @foreach($prescription->medicines as $medicine)
            <tr>
                <td><strong>{{ strtoupper($medicine->medicine->generic_name ?? $medicine->medicine->name) }} {{ $medicine->medicine->strength ?? '' }}</strong></td>
                <td>{{ $medicine->dosage }}</td>
                <td>{{ strtoupper($medicine->frequency) }}</td>
                <td>{{ $medicine->duration }}</td>
                <td>{{ $medicine->instructions ?? 'TAKE AS DIRECTED' }}</td>
            </tr>
            @endforeach
        </tbody>
    </table>

    @if($prescription->pd_system)
    <div class="pd-section">
        <h3>Peritoneal Dialysis Prescription:</h3>
        
        <table style="width: 100%; margin-bottom: 10px;">
            <tr>
                <td style="width: 150px;"><strong>System:</strong></td>
                <td>{{ $prescription->pd_system }}</td>
            </tr>
            <tr>
                <td><strong>Fill Volume:</strong></td>
                <td>{{ $prescription->pd_fill_volume }} L</td>
            </tr>
            <tr>
                <td><strong>Exchanges:</strong></td>
                <td>{{ $prescription->pd_exchanges }}</td>
            </tr>
            <tr>
                <td><strong>Modality:</strong></td>
                <td>{{ $prescription->pd_modality }}</td>
            </tr>
            <tr>
                <td><strong>Dwell Time:</strong></td>
                <td>{{ $prescription->pd_dwell_time }} hours</td>
            </tr>
            <tr>
                <td><strong>Total Exchanges:</strong></td>
                <td>{{ $prescription->pd_total_exchanges }}</td>
            </tr>
        </table>
        
        @if($prescription->pd_bag_percentages && $prescription->pd_bag_counts)
        <p><strong>Bag Distribution:</strong>
            @php
                $percentages = explode(',', $prescription->pd_bag_percentages);
                $counts = explode(',', $prescription->pd_bag_counts);
            @endphp
            @for($i = 0; $i < count($percentages); $i++)
                {{ trim(str_replace('%', '', $percentages[$i])) }}% ({{ trim($counts[$i] ?? 0) }} bags)
                @if($i < count($percentages) - 1), @endif
            @endfor
        </p>
        @endif
    </div>
    @endif

    @if($prescription->additional_instructions)
    <div class="additional-instructions">
        <strong>Additional Instructions:</strong><br>
        {{ $prescription->additional_instructions }}
    </div>
    @endif

    <div class="footer">
        <div class="doctor-info">
            <table style="width: 100%;">
                <tr>
                    <td style="width: 70%;"></td>
                    <td style="text-align: center;">
                        @php
                            $currentDoctor = $doctor ?? $prescription->doctor;
                            $doctorName = ($currentDoctor->first_name ?? '') . ' ' . ($currentDoctor->last_name ?? '');
                            $doctorLicense = $currentDoctor->Doc_license ?? 'N/A';
                            $eSignature = $currentDoctor->e_signature ?? null;
                            
                            // Log for debugging
                            \Illuminate\Support\Facades\Log::info('PDF Doctor Data:', [
                                'doctor_name' => $doctorName,
                                'doctor_license' => $doctorLicense,
                                'has_e_signature' => !empty($eSignature),
                                'e_signature_type' => $eSignature ? gettype($eSignature) : 'null',
                                'e_signature_length' => $eSignature ? strlen($eSignature) : 0
                            ]);
                        @endphp

                        @if(!empty($eSignature))
                            <div class="signature-container">
                                <!-- Handle both base64 and URL signatures -->
                                @if(strpos($eSignature, 'data:image') === 0)
                                    <!-- Base64 encoded image -->
                                    <img src="{{ $eSignature }}" alt="Doctor Signature" class="signature-image" style="max-width: 200px; max-height: 80px;">
                                @elseif(strpos($eSignature, 'http') === 0 || strpos($eSignature, '/') === 0)
                                    <!-- URL or file path -->
                                    <img src="{{ $eSignature }}" alt="Doctor Signature" class="signature-image" style="max-width: 200px; max-height: 80px;">
                                @else
                                    <!-- Assume it's base64 without data URI -->
                                    <img src="data:image/png;base64,{{ $eSignature }}" alt="Doctor Signature" class="signature-image" style="max-width: 200px; max-height: 80px;">
                                @endif
                                <div class="doctor-signature">
                                    <strong>Dr. {{ $doctorName }}</strong><br>
                                    <em>Nephrologist</em><br>
                                    License No: {{ $doctorLicense }}<br>
                                    Date: {{ \Carbon\Carbon::parse($prescription->created_at)->format('F d, Y') }}
                                </div>
                            </div>
                        @else
                            <div class="doctor-signature">
                                <strong>Dr. {{ $doctorName }}</strong><br>
                                <em>Nephrologist</em><br>
                                License No: {{ $doctorLicense }}<br>
                                Date: {{ \Carbon\Carbon::parse($prescription->created_at)->format('F d, Y') }}
                            </div>
                        @endif
                    </td>
                </tr>
            </table>
        </div>
    </div>
</body>
</html>