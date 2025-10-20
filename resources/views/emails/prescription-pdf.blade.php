<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Prescription - {{ $patient->user->first_name }} {{ $patient->user->last_name }}</title>
    <style>
        body { 
            font-family: Arial, sans-serif; 
            margin: 40px; 
            line-height: 1.4;
            color: #333;
        }
        .header { 
            text-align: center; 
            margin-bottom: 30px; 
            border-bottom: 2px solid #333; 
            padding-bottom: 20px; 
        }
        .header h1 {
            margin: 0;
            font-size: 24px;
            color: #2c5aa0;
        }
        .header h2 {
            margin: 5px 0;
            font-size: 18px;
            color: #555;
        }
        .patient-info { 
            margin-bottom: 20px; 
            padding: 15px;
            background: #f9f9f9;
            border-radius: 5px;
        }
        .patient-info p {
            margin: 5px 0;
        }
        .medicine-table { 
            width: 100%; 
            border-collapse: collapse; 
            margin-bottom: 20px; 
        }
        .medicine-table th, .medicine-table td { 
            border: 1px solid #ddd; 
            padding: 10px; 
            text-align: left; 
        }
        .medicine-table th { 
            background-color: #2c5aa0; 
            color: white;
            font-weight: bold;
        }
        .medicine-table tr:nth-child(even) {
            background-color: #f9f9f9;
        }
        .pd-info { 
            margin-top: 20px; 
            padding: 15px;
            background: #f0f8ff;
            border-radius: 5px;
            border-left: 4px solid #2c5aa0;
        }
        .footer { 
            margin-top: 50px; 
            border-top: 1px solid #333; 
            padding-top: 20px; 
        }
        .signature { 
            float: right; 
            text-align: center;
            margin-top: 30px;
        }
        .e-signature {
            max-width: 200px;
            max-height: 80px;
            border: 1px solid #ddd;
            padding: 5px;
            background: white;
        }
        .doctor-info {
            margin-top: 10px;
            font-size: 14px;
        }
        .additional-instructions {
            margin-top: 20px;
            padding: 15px;
            background: #fff8e1;
            border-radius: 5px;
            border-left: 4px solid #ffc107;
        }
        .section-title {
            font-size: 16px;
            font-weight: bold;
            color: #2c5aa0;
            margin-bottom: 10px;
            border-bottom: 1px solid #eee;
            padding-bottom: 5px;
        }
        .watermark {
            position: fixed;
            bottom: 50%;
            right: 50%;
            transform: translate(50%, 50%) rotate(-45deg);
            font-size: 80px;
            color: rgba(0,0,0,0.1);
            z-index: -1;
            font-weight: bold;
        }
    </style>
</head>
<body>
    <div class="watermark">PRESCRIPTION</div>
    
    <div class="header">
        <h1>NATIONAL KIDNEY AND TRANSPLANT INSTITUTE</h1>
        <h2>Department of Adult Nephrology</h2>
        <h3>OPD-General Nephrology Form</h3>
        <h3>OUT PATIENT PRESCRIPTION</h3>
    </div>

    <div class="patient-info">
        <p><strong>NAME (Last,First Middle):</strong> {{ strtoupper($patient->user->last_name ?? '') }}, {{ strtoupper($patient->user->first_name ?? '') }} {{ strtoupper($patient->user->middle_name ?? '') }}</p>
        <p><strong>HOSPITAL #:</strong> {{ $patient->hospitalNumber ?? 'N/A' }} 
           <strong>BIRTHDATE:</strong> {{ $patient->user->date_of_birth ? \Carbon\Carbon::parse($patient->user->date_of_birth)->format('m/d/Y') : 'N/A' }} 
           <strong>SEX:</strong> {{ $patient->user->gender ?? 'N/A' }} 
           <strong>Date:</strong> {{ now()->format('m/d/Y h:i:s A') }}</p>
    </div>

    @if($medicines && count($medicines) > 0)
    <div class="section-title">PRESCRIBED MEDICATIONS</div>
    <table class="medicine-table">
        <thead>
            <tr>
                <th>Medication</th>
                <th>Generic Name</th>
                <th>Dosage</th>
                <th>Frequency</th>
                <th>Duration</th>
                <th>Instructions</th>
            </tr>
        </thead>
        <tbody>
            @foreach($medicines as $medicine)
            <tr>
                <td><strong>{{ $medicine->medicine->name ?? 'Unknown Medicine' }}</strong></td>
                <td>{{ $medicine->medicine->generic_name ?? 'N/A' }}</td>
                <td>{{ $medicine->dosage ?? 'N/A' }}</td>
                <td>{{ $medicine->frequency ?? 'N/A' }}</td>
                <td>{{ $medicine->duration ?? 'N/A' }}</td>
                <td>{{ $medicine->instructions ?? 'N/A' }}</td>
            </tr>
            @endforeach
        </tbody>
    </table>
    @else
    <div class="section-title">PRESCRIBED MEDICATIONS</div>
    <p>No medications prescribed.</p>
    @endif

    @if($prescription->pd_system)
    <div class="section-title">PERITONEAL DIALYSIS PRESCRIPTION</div>
    <div class="pd-info">
        <p><strong>PD System:</strong> {{ $prescription->pd_system ?? 'N/A' }}</p>
        <p><strong>PD Modality:</strong> {{ $prescription->pd_modality ?? 'N/A' }}</p>
        <p><strong>Total Exchanges per Day:</strong> {{ $prescription->pd_total_exchanges ?? 'N/A' }}</p>
        <p><strong>Fill Volume:</strong> {{ $prescription->pd_fill_volume ?? 'N/A' }} L</p>
        <p><strong>Dwell Time:</strong> {{ $prescription->pd_dwell_time ?? 'N/A' }} hours</p>
        
        @if($prescription->pd_exchanges)
        <p><strong>Exchanges:</strong> {{ $prescription->pd_exchanges }}</p>
        @endif
        
        @if($prescription->pd_bag_percentages && $prescription->pd_bag_counts)
        <p><strong>Bag Distribution:</strong> 
            @php
                $percentages = explode(',', $prescription->pd_bag_percentages);
                $counts = explode(',', $prescription->pd_bag_counts);
                $distribution = [];
                for($i = 0; $i < min(count($percentages), count($counts)); $i++) {
                    $distribution[] = trim($percentages[$i]) . ': ' . trim($counts[$i]) . ' bags';
                }
                echo implode(', ', $distribution);
            @endphp
        </p>
        @endif
    </div>
    @endif

    @if($prescription->additional_instructions)
    <div class="section-title">ADDITIONAL INSTRUCTIONS</div>
    <div class="additional-instructions">
        <p>{{ $prescription->additional_instructions }}</p>
    </div>
    @endif

    <div class="footer">
        <div class="signature">
            @if($doctor->e_signature)
                <div class="e-signature">
                    <img src="{{ $doctor->e_signature }}" alt="Doctor's E-Signature" style="max-width: 180px; max-height: 60px;">
                </div>
            @else
                <div style="height: 60px; border-bottom: 1px solid #333; width: 200px; margin-bottom: 10px;"></div>
            @endif
            
            <div class="doctor-info">
                <p><strong>{{ $doctor->first_name }} {{ $doctor->last_name }}</strong></p>
                <p>License No: {{ $doctor->Doc_license ?? 'N/A' }}</p>
                <p>ADULT NEPHROLOGY</p>
                <p>Date: {{ now()->format('m/d/Y') }}</p>
                @if($doctor->e_signature_date)
                <p>E-Signed: {{ \Carbon\Carbon::parse($doctor->e_signature_date)->format('m/d/Y') }}</p>
                @endif
            </div>
        </div>
        <div style="clear: both;"></div>
    </div>
</body>
</html>