<?php

namespace App\Http\Controllers;

use App\Models\Treatment;
use App\Models\Insolution;
use App\Models\Outsolution;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;

class CUpSidePatientTreatController extends Controller
{
    /**
     * Get patient treatment data with related in/out solution data
     */
    public function getPatientTreatments($patientId)
    {
        try {
            Log::info('Fetching treatments for patient ID: ' . $patientId);
            
            // Verify the patient exists
            $patient = User::where('userID', $patientId)->first();

            if (!$patient) {
                return response()->json([
                    'success' => false,
                    'message' => 'Patient not found'
                ], 404);
            }

            // Get treatments with separate queries to avoid join issues
            $treatments = Treatment::where('patientID', $patientId)
                ->orderBy('treatmentDate', 'desc')
                ->get();

            $enrichedTreatments = [];
            
            foreach ($treatments as $treatment) {
                $insolution = null;
                $outsolution = null;
                
                // Get insolution data if IN_ID exists
                if (!empty($treatment->IN_ID)) {
                    $insolution = Insolution::where('IN_ID', $treatment->IN_ID)->first();
                }
                
                // Get outsolution data if OUT_ID exists
                if (!empty($treatment->OUT_ID)) {
                    $outsolution = Outsolution::where('OUT_ID', $treatment->OUT_ID)->first();
                }
                
                // Calculate balance - use safe access with null coalescing
                $volumeIn = $insolution->VolumeIn ?? 0;
                $volumeOut = $outsolution->VolumeOut ?? 0;
                $balance = $volumeOut - $volumeIn;
                
                $enrichedTreatments[] = [
                    'Treatment_ID' => $treatment->Treatment_ID,
                    'patientID' => $treatment->patientID,
                    'TreatmentStatus' => $treatment->TreatmentStatus,
                    'Balances' => $balance,
                    'treatmentDate' => $treatment->treatmentDate,
                    'bagSerialNumber' => $treatment->bagSerialNumber,
                    'dry_night' => $treatment->dry_night,
                    'VolumeIn' => $volumeIn,
                    'VolumeOut' => $volumeOut,
                    'Color' => $outsolution->Color ?? null,
                    'Notes' => $outsolution->Notes ?? null,
                    'Dialysate' => $insolution->Dialysate ?? null,
                    'Dwell' => $insolution->Dwell ?? null,
                    'InStarted' => $insolution->InStarted ?? null,
                    'InFinished' => $insolution->InFinished ?? null,
                    'DrainStarted' => $outsolution->DrainStarted ?? null,
                    'DrainFinished' => $outsolution->DrainFinished ?? null
                ];
            }

            return response()->json([
                'success' => true,
                'patient' => [
                    'userID' => $patient->userID,
                    'name' => $patient->name,
                    'date_of_birth' => $patient->date_of_birth,
                    'gender' => $patient->gender,
                    'hospitalNumber' => $patient->hospitalNumber,
                    'modality' => $patient->modality ?? 'PD' // Add default modality
                ],
                'treatments' => $enrichedTreatments,
                'alerts' => [] // Return empty array for alerts as requested
            ]);

        } catch (\Exception $e) {
            Log::error('Error fetching patient treatments: ' . $e->getMessage());
            Log::error('Error in file: ' . $e->getFile() . ' on line: ' . $e->getLine());
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch patient treatment data',
                'error' => env('APP_DEBUG') ? $e->getMessage() : 'Internal server error'
            ], 500);
        }
    }
}