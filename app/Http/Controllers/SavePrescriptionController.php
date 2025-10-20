<?php

namespace App\Http\Controllers;

use App\Models\Prescription;
use App\Models\PrescriptionMedicine;
use App\Models\Schedule;
use App\Models\User;
use App\Models\Patient;
use App\Models\Queue;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Carbon\Carbon;
use PDF;

class SavePrescriptionController extends Controller
{
    public function savePrescription(Request $request)
    {
        Log::info('=== PRESCRIPTION SAVE REQUEST STARTED ===');
        Log::info('Prescription save request received', $request->all());
        
        DB::beginTransaction();
        
        try {
            $validator = Validator::make($request->all(), [
                'patientID' => 'required|integer|exists:patients,patientID',
                'medicines' => 'required|array|min:1',
                'medicines.*.medicine_id' => 'required|integer|exists:medicines,id',
                'medicines.*.dosage' => 'required|string|max:255',
                'medicines.*.frequency' => 'required|string|max:255',
                'medicines.*.duration' => 'required|string|max:255',
                'medicines.*.instructions' => 'nullable|string',
                'additional_instructions' => 'nullable|string',
                'pd_data' => 'nullable|array',
                'doctor_id' => 'nullable|integer|exists:users,userID'
            ]);

            if ($validator->fails()) {
                Log::error('Validation failed', $validator->errors()->toArray());
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed. Please check your input.',
                    'errors' => $validator->errors()
                ], 422);
            }

            // Get patient data with user relationship
            $patient = Patient::with('user')->find($request->patientID);
            if (!$patient) {
                throw new \Exception('Patient not found with ID: ' . $request->patientID);
            }

            if (!$patient->user) {
                throw new \Exception('User record not found for patient ID: ' . $request->patientID);
            }

            Log::info('=== PATIENT VERIFICATION ===');
            Log::info('Patient data:', [
                'patientID' => $patient->patientID,
                'userID' => $patient->userID,
                'patient_name' => $patient->user->first_name . ' ' . $patient->user->last_name,
                'patient_email' => $patient->user->email
            ]);

            // Get doctor ID - prioritize request parameter, then fall back to authenticated user
            $doctorId = $this->getDoctorId($request);
            $doctor = User::where('userID', $doctorId)->where('userLevel', 'doctor')->first();

            if (!$doctor) {
                throw new \Exception('Doctor not found with ID: ' . $doctorId . ' or user is not a doctor');
            }

            Log::info('=== DOCTOR VERIFICATION ===');
            Log::info('Doctor data:', [
                'doctor_userID' => $doctor->userID,
                'doctor_name' => $doctor->first_name . ' ' . $doctor->last_name,
                'doctor_license' => $doctor->Doc_license,
                'has_e_signature' => !empty($doctor->e_signature),
                'userLevel' => $doctor->userLevel
            ]);

            // Extract PD data
            $pdData = $request->pd_data ?? [];
            
            // Get total exchanges (number of columns/non-empty concentrations)
            $totalExchanges = $pdData['totalExchanges'] ?? 0;
            
            // Get exchanges (solution concentrations) as comma-separated string
            $exchangesString = '';
            if (!empty($pdData['exchanges'])) {
                $exchangesString = is_array($pdData['exchanges']) 
                    ? implode(', ', array_filter($pdData['exchanges'])) 
                    : $pdData['exchanges'];
            }
            
            // Format bag percentages as comma-separated string
            $bagPercentagesString = '';
            if (!empty($pdData['bagPercentages'])) {
                $bagPercentagesString = is_array($pdData['bagPercentages'])
                    ? implode(', ', array_filter($pdData['bagPercentages']))
                    : $pdData['bagPercentages'];
            }
            
            // Format bag counts as comma-separated string
            $bagCountsString = '';
            if (!empty($pdData['bagCounts'])) {
                $bagCountsString = is_array($pdData['bagCounts'])
                    ? implode(', ', array_filter($pdData['bagCounts']))
                    : $pdData['bagCounts'];
            }
            
            // Convert fillVolume and dwellTime to proper format
            $fillVolume = null;
            if (!empty($pdData['fillVolume'])) {
                $fillVolume = $this->formatVolume($pdData['fillVolume']);
            }
            
            $dwellTime = null;
            if (!empty($pdData['dwellTime'])) {
                $dwellTime = $this->formatDwellTime($pdData['dwellTime']);
            }
            
            Log::info('=== PD DATA PROCESSING ===');
            Log::info('PD Data received:', $pdData);
            Log::info('Processed PD values:', [
                'fillVolume' => $fillVolume,
                'dwellTime' => $dwellTime,
                'totalExchanges' => $totalExchanges,
                'exchangesString' => $exchangesString,
                'bagPercentagesString' => $bagPercentagesString,
                'bagCountsString' => $bagCountsString
            ]);

            Log::info('=== PRESCRIPTION CREATION DETAILS ===');
            Log::info('Creating prescription with CORRECT IDs:', [
                'patientID (from patients table)' => $patient->patientID,
                'userID (patient userID from users table)' => $patient->userID,
                'doctor_userID (prescriber from users table)' => $doctor->userID,
                'patient_name' => $patient->user->first_name . ' ' . $patient->user->last_name,
                'doctor_name' => $doctor->first_name . ' ' . $doctor->last_name
            ]);

            // Create prescription with CORRECT IDs
            $prescription = Prescription::create([
                'patientID' => $patient->patientID,
                'userID' => $patient->userID,
                'doctor_userID' => $doctor->userID,
                'additional_instructions' => $request->additional_instructions,
                'pd_system' => $pdData['system'] ?? null,
                'pd_modality' => $pdData['modality'] ?? null,
                'pd_total_exchanges' => $totalExchanges,
                'pd_fill_volume' => $fillVolume,
                'pd_dwell_time' => $dwellTime,
                'pd_exchanges' => $exchangesString,
                'pd_bag_percentages' => $bagPercentagesString,
                'pd_bag_counts' => $bagCountsString
            ]);

            Log::info('✅ Prescription created with ID: ' . $prescription->id);
            Log::info('✅ CORRECT IDs assigned to prescription:', [
                'prescription_patientID' => $prescription->patientID,
                'prescription_userID' => $prescription->userID,
                'prescription_doctor_userID' => $prescription->doctor_userID,
                'pd_fill_volume' => $prescription->pd_fill_volume,
                'pd_dwell_time' => $prescription->pd_dwell_time
            ]);

            // Create prescription medicines with CORRECT IDs
            $prescriptionMedicines = [];
            foreach ($request->medicines as $medicineData) {
                $prescriptionMedicine = PrescriptionMedicine::create([
                    'prescription_id' => $prescription->id,
                    'patientID' => $patient->patientID,
                    'patient_userID' => $patient->userID,
                    'doctor_userID' => $doctor->userID,
                    'medicine_id' => $medicineData['medicine_id'],
                    'dosage' => $medicineData['dosage'],
                    'frequency' => $medicineData['frequency'],
                    'duration' => $medicineData['duration'],
                    'instructions' => $medicineData['instructions'] ?? null
                ]);
                
                $prescriptionMedicines[] = $prescriptionMedicine;
                
                Log::info('✅ Medicine added to prescription with correct IDs:', [
                    'prescription_id' => $prescription->id,
                    'patientID' => $patient->patientID,
                    'patient_userID' => $patient->userID,
                    'doctor_userID' => $doctor->userID,
                    'medicine_id' => $medicineData['medicine_id']
                ]);
            }

            // Update both schedule and queue status to completed
            $updateResult = $this->updateScheduleAndQueueStatus($patient, $doctor);

            // Generate PDF and send email
            $emailResult = $this->sendPrescriptionEmail($prescription, $prescriptionMedicines, $patient, $doctor, $pdData);

            DB::commit();
            
            Log::info('=== PRESCRIPTION SAVE COMPLETED SUCCESSFULLY ===');
            Log::info('Final verification - CORRECT IDs assigned:', [
                'prescription_table' => [
                    'patientID' => $prescription->patientID,
                    'userID' => $prescription->userID,
                    'doctor_userID' => $prescription->doctor_userID,
                    'pd_fill_volume' => $prescription->pd_fill_volume,
                    'pd_dwell_time' => $prescription->pd_dwell_time
                ],
                'prescription_medicine_table' => [
                    'patientID' => $patient->patientID,
                    'patient_userID' => $patient->userID,
                    'doctor_userID' => $doctor->userID,
                    'count' => count($prescriptionMedicines)
                ],
                'patient_info' => [
                    'patientID' => $patient->patientID,
                    'userID' => $patient->userID,
                    'name' => $patient->user->first_name . ' ' . $patient->user->last_name
                ],
                'doctor_info' => [
                    'userID' => $doctor->userID,
                    'name' => $doctor->first_name . ' ' . $doctor->last_name
                ]
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Prescription saved successfully and checkup marked as completed',
                'prescription_id' => $prescription->id,
                'status_updates' => $updateResult,
                'email_sent' => $emailResult['success'],
                'email_message' => $emailResult['message'],
                'patient_info' => [
                    'patientID' => $patient->patientID,
                    'userID' => $patient->userID,
                    'name' => $patient->user->first_name . ' ' . $patient->user->last_name,
                    'email' => $patient->user->email
                ],
                'doctor_info' => [
                    'userID' => $doctor->userID,
                    'name' => $doctor->first_name . ' ' . $doctor->last_name
                ],
                'assigned_ids' => [
                    'prescription' => [
                        'patientID' => $prescription->patientID,
                        'userID' => $prescription->userID,
                        'doctor_userID' => $prescription->doctor_userID,
                    ],
                    'prescription_medicines' => [
                        'patientID' => $patient->patientID,
                        'patient_userID' => $patient->userID,
                        'doctor_userID' => $doctor->userID,
                        'count' => count($prescriptionMedicines)
                    ]
                ],
                'pd_data_saved' => [
                    'fill_volume' => $prescription->pd_fill_volume,
                    'dwell_time' => $prescription->pd_dwell_time,
                    'total_exchanges' => $prescription->pd_total_exchanges
                ]
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('❌ Prescription save failed: ' . $e->getMessage());
            Log::error('Stack trace: ' . $e->getTraceAsString());

            return response()->json([
                'success' => false,
                'message' => 'Failed to save prescription: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get the correct doctor ID from request or session
     */
    private function getDoctorId(Request $request)
    {
        // Priority 1: Check if doctor_id is explicitly provided in request
        if ($request->has('doctor_id') && !empty($request->doctor_id)) {
            $doctorId = $request->doctor_id;
            Log::info('Using doctor_id from request: ' . $doctorId);
            return $doctorId;
        }

        // Priority 2: Check if there's a doctor ID in the session
        if (session()->has('current_doctor_id')) {
            $doctorId = session('current_doctor_id');
            Log::info('Using doctor_id from session: ' . $doctorId);
            return $doctorId;
        }

        // Priority 3: Try to get from authenticated user (only if they are a doctor)
        if (auth()->check()) {
            $user = auth()->user();
            if ($user->userLevel === 'doctor') {
                Log::info('Using authenticated doctor ID: ' . $user->userID);
                return $user->userID;
            }
        }

        // Priority 4: Try to find the doctor from the patient's current queue or schedule
        if ($request->has('patientID')) {
            $doctorId = $this->findDoctorFromPatientQueue($request->patientID);
            if ($doctorId) {
                Log::info('Using doctor_id from patient queue: ' . $doctorId);
                return $doctorId;
            }
        }

        // Fallback: Throw exception if no doctor found
        throw new \Exception('Unable to determine doctor ID. Please provide doctor_id in request.');
    }

    /**
     * Find doctor ID from patient's current queue or schedule
     */
    private function findDoctorFromPatientQueue($patientId)
    {
        try {
            $patient = Patient::with('user')->find($patientId);
            if (!$patient) {
                return null;
            }

            // Try to find from queue
            $queueRecord = DB::table('queue')
                ->where('userID', $patient->userID)
                ->whereIn('status', ['waiting', 'in-progress'])
                ->orderBy('appointment_date', 'desc')
                ->first();

            if ($queueRecord && !empty($queueRecord->doctor_id)) {
                return $queueRecord->doctor_id;
            }

            // Try to find from schedule
            $schedule = Schedule::where('userID', $patient->userID)
                ->whereIn('checkup_status', ['Pending', 'pending', 'In Progress'])
                ->orderBy('appointment_date', 'desc')
                ->first();

            if ($schedule && !empty($schedule->doctor_id)) {
                return $schedule->doctor_id;
            }

            return null;

        } catch (\Exception $e) {
            Log::error('Error finding doctor from patient queue: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Format volume value for database storage
     */
    private function formatVolume($volume)
    {
        if (empty($volume)) {
            return null;
        }

        if (is_numeric($volume)) {
            return floatval($volume);
        }

        if (is_string($volume)) {
            $cleaned = preg_replace('/[^\d.]/', '', $volume);
            if (is_numeric($cleaned)) {
                return floatval($cleaned);
            }
        }

        return null;
    }

    /**
     * Format dwell time value for database storage
     */
    private function formatDwellTime($dwellTime)
    {
        if (empty($dwellTime)) {
            return null;
        }

        if (is_numeric($dwellTime)) {
            return floatval($dwellTime);
        }

        if (is_string($dwellTime)) {
            $cleaned = preg_replace('/[^\d.]/', '', $dwellTime);
            if (is_numeric($cleaned)) {
                return floatval($cleaned);
            }
            
            if (preg_match('/(\d+(?:\.\d+)?)\s*(hour|hr|h|minute|min|m)/i', $dwellTime, $matches)) {
                $value = floatval($matches[1]);
                $unit = strtolower($matches[2]);
                
                if (in_array($unit, ['minute', 'min', 'm'])) {
                    return $value / 60;
                }
                
                return $value;
            }
        }

        return null;
    }

    /**
     * Update both schedule and queue status to completed for the patient
     */
    private function updateScheduleAndQueueStatus($patient, $doctor = null)
    {
        $result = [
            'schedule_updated' => false,
            'queue_updated' => false,
            'schedule_id' => null,
            'queue_id' => null,
            'patient_userID' => $patient->userID,
            'patient_name' => $patient->user->first_name . ' ' . $patient->user->last_name,
            'doctor_id' => $doctor ? $doctor->userID : null,
            'debug_info' => [],
            'errors' => []
        ];

        try {
            $patientId = $patient->patientID;
            $patientUserID = $patient->userID;

            Log::info('=== STARTING STATUS UPDATE ===');
            Log::info('Updating status for patient:', [
                'patientID' => $patientId,
                'patient_userID' => $patientUserID,
                'patient_name' => $result['patient_name'],
                'doctor_id' => $result['doctor_id']
            ]);

            // Find queue record
            $queueRecord = DB::table('queue')
                ->where('userID', $patientUserID)
                ->whereIn('status', ['waiting', 'in-progress'])
                ->orderBy('appointment_date', 'desc')
                ->first();

            if (!$queueRecord) {
                Log::error('❌ No active queue found for patient userID: ' . $patientUserID);
                $result['errors'][] = 'No active queue found for this patient';
                return $result;
            }

            Log::info('✅ QUEUE RECORD FOUND:', [
                'queue_id' => $queueRecord->queue_id,
                'schedule_id' => $queueRecord->schedule_id,
                'userID' => $queueRecord->userID,
                'doctor_id' => $queueRecord->doctor_id,
                'appointment_date' => $queueRecord->appointment_date,
                'status' => $queueRecord->status,
                'checkup_status' => $queueRecord->checkup_status
            ]);

            // Find the schedule using patient's userID
            $schedule = null;
            
            if ($queueRecord->schedule_id) {
                $schedule = Schedule::where('schedule_id', $queueRecord->schedule_id)->first();
                if ($schedule) {
                    Log::info('✅ SCHEDULE FOUND using queue schedule_id: ' . $queueRecord->schedule_id);
                }
            }

            if (!$schedule) {
                $schedule = Schedule::where('userID', $patientUserID)
                    ->whereIn('checkup_status', ['Pending', 'pending'])
                    ->orderBy('appointment_date', 'desc')
                    ->first();
                if ($schedule) {
                    Log::info('✅ SCHEDULE FOUND using patient userID: ' . $patientUserID);
                }
            }

            if ($schedule) {
                Log::info('✅ CORRECT SCHEDULE IDENTIFIED:', [
                    'schedule_id' => $schedule->schedule_id,
                    'patient_id' => $schedule->patient_id,
                    'userID' => $schedule->userID,
                    'doctor_id' => $schedule->doctor_id,
                    'appointment_date' => $schedule->appointment_date,
                    'current_checkup_status' => $schedule->checkup_status
                ]);

                // UPDATE SCHEDULE
                $originalScheduleStatus = $schedule->checkup_status;
                $schedule->checkup_status = 'Completed';
                $schedule->checkup_remarks = 'Prescription completed on ' . Carbon::now()->format('Y-m-d H:i:s');
                
                if ($schedule->save()) {
                    $result['schedule_updated'] = true;
                    $result['schedule_id'] = $schedule->schedule_id;
                    Log::info('✅ Schedule updated from "' . $originalScheduleStatus . '" to "Completed"');
                } else {
                    Log::error('❌ Failed to save schedule update');
                    $result['errors'][] = 'Failed to update schedule';
                }

                // UPDATE THE QUEUE
                Log::info('🔄 Updating queue with queue_id: ' . $queueRecord->queue_id);
                
                $rowsAffected = DB::table('queue')
                    ->where('queue_id', $queueRecord->queue_id)
                    ->update([
                        'status' => 'completed',
                        'checkup_status' => 'Completed',
                        'updated_at' => Carbon::now()
                    ]);

                if ($rowsAffected > 0) {
                    $result['queue_updated'] = true;
                    $result['queue_id'] = $queueRecord->queue_id;
                    Log::info('✅ Queue updated successfully, rows affected: ' . $rowsAffected);
                    
                    $updatedQueue = DB::table('queue')->where('queue_id', $queueRecord->queue_id)->first();
                    Log::info('✅ Queue update verified:', [
                        'queue_id' => $updatedQueue->queue_id,
                        'new_status' => $updatedQueue->status,
                        'new_checkup_status' => $updatedQueue->checkup_status
                    ]);
                } else {
                    Log::error('❌ Failed to update queue');
                    $result['errors'][] = 'Failed to update queue';
                }

            } else {
                Log::warning('❌ No schedule found for patient');
                $result['errors'][] = 'No schedule found for this patient';
            }

            Log::info('=== STATUS UPDATE COMPLETED ===', $result);

        } catch (\Exception $e) {
            Log::error('❌ Error in updateScheduleAndQueueStatus: ' . $e->getMessage());
            $result['errors'][] = $e->getMessage();
        }

        return $result;
    }

    /**
     * Generate PDF and send email to patient
     */
    /**
 * Generate PDF and send email to patient
 */
private function sendPrescriptionEmail($prescription, $prescriptionMedicines, $patient, $doctor, $pdData)
{
    $result = ['success' => false, 'message' => ''];
    
    try {
        // Get patient email using the userID from the patient object
        $patientEmail = $patient->user->email;
        
        if (!$patientEmail) {
            $message = 'Patient email not found for userID: ' . $patient->userID . ', skipping email sending';
            Log::warning($message);
            $result['message'] = $message;
            return $result;
        }

        Log::info('=== STARTING EMAIL SENDING PROCESS ===');
        Log::info('Sending prescription email using patient userID:', [
            'patient_userID' => $patient->userID,
            'patient_name' => $patient->user->first_name . ' ' . $patient->user->last_name,
            'patient_email' => $patientEmail,
            'doctor_name' => $doctor->first_name . ' ' . $doctor->last_name,
            'doctor_userID' => $doctor->userID
        ]);

        $data = [
            'prescription' => $prescription,
            'medicines' => $prescriptionMedicines,
            'patient' => $patient,
            'doctor' => $doctor,
            'pdData' => $pdData,
            'currentDate' => Carbon::now()->format('F d, Y')
        ];

        // Generate PDF
        Log::info('Generating PDF for patient userID: ' . $patient->userID);
        $pdf = PDF::loadView('prescriptions.pdf', $data);
        $pdfContent = $pdf->output();
        Log::info('PDF generated successfully for patient userID: ' . $patient->userID . ', size: ' . strlen($pdfContent) . ' bytes');

        // Send email using patient's email from userID
        Log::info('Sending email to patient userID: ' . $patient->userID . ' at email: ' . $patientEmail);
        
        Mail::send('emails.prescription', $data, function($message) use ($patient, $patientEmail, $pdfContent, $doctor) {
            $message->to($patientEmail)
                    ->subject('Your Prescription from Dr. ' . $doctor->first_name . ' ' . $doctor->last_name)
                    ->attachData($pdfContent, 
                               'prescription_' . $patient->patientID . '_' . date('Y-m-d') . '.pdf', 
                               ['mime' => 'application/pdf']);
            
            Log::info('Email composed and sent to patient userID: ' . $patient->userID . ' at: ' . $patientEmail);
        });

        // Check for email failures
        $failures = Mail::failures();
        if (count($failures) > 0) {
            Log::error('Email failed to send for patient userID: ' . $patient->userID . '. Failures: ' . implode(', ', $failures));
            $result['message'] = 'Email failed to send to: ' . implode(', ', $failures);
            return $result;
        }

        Log::info('✅ Prescription email sent successfully to patient userID: ' . $patient->userID . ' at: ' . $patientEmail);
        $result['success'] = true;
        $result['message'] = 'Email sent successfully to ' . $patientEmail;
        
    } catch (\Exception $e) {
        Log::error('❌ Failed to send prescription email for patient userID: ' . $patient->userID);
        Log::error('Email error details:', [
            'patient_userID' => $patient->userID,
            'patient_email' => $patientEmail ?? 'not found',
            'doctor_userID' => $doctor->userID,
            'error' => $e->getMessage()
        ]);
        
        $result['message'] = 'Email sending failed: ' . $e->getMessage();
    }

    return $result;
}

    /**
     * Get patient prescription medicines
     */
    public function getPatientPrescriptionMedicines(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'patientID' => 'required|integer|exists:patients,patientID'
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed',
                    'errors' => $validator->errors()
                ], 422);
            }

            $patientID = $request->patientID;

            $prescriptionMedicines = PrescriptionMedicine::with(['medicine', 'prescription'])
                ->where('patientID', $patientID)
                ->orderBy('created_at', 'desc')
                ->get();

            return response()->json([
                'success' => true,
                'data' => $prescriptionMedicines,
                'count' => $prescriptionMedicines->count()
            ]);

        } catch (\Exception $e) {
            Log::error('Get patient prescription medicines failed: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch prescription medicines'
            ], 500);
        }
    }

    /**
     * Get user prescription medicines (for patients to view their own medicines)
     */
    public function getUserPrescriptionMedicines(Request $request)
    {
        try {
            $userID = auth()->id();

            if (!$userID) {
                return response()->json([
                    'success' => false,
                    'message' => 'User not authenticated'
                ], 401);
            }

            // Find patient record using the authenticated user's userID
            $patient = Patient::where('userID', $userID)->first();
            
            if (!$patient) {
                return response()->json([
                    'success' => false,
                    'message' => 'Patient record not found for this user'
                ], 404);
            }

            $prescriptionMedicines = PrescriptionMedicine::with(['medicine', 'prescription'])
                ->where('patient_userID', $userID)
                ->orderBy('created_at', 'desc')
                ->get();

            return response()->json([
                'success' => true,
                'data' => $prescriptionMedicines,
                'count' => $prescriptionMedicines->count()
            ]);

        } catch (\Exception $e) {
            Log::error('Get user prescription medicines failed: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch prescription medicines'
            ], 500);
        }
    }

    public function getPatientPrescriptions($patientId)
    {
        try {
            Log::info('Fetching prescriptions for patient ID: ' . $patientId);

            $patient = Patient::with('user')->find($patientId);
            if (!$patient) {
                return response()->json([
                    'success' => false,
                    'message' => 'Patient not found'
                ], 404);
            }

            $prescriptions = Prescription::with([
                'medicines.medicine',
                'patient.user',
                'doctor'
            ])
            ->where('patientID', $patientId)
            ->orderBy('created_at', 'desc')
            ->get();

            Log::info('Found ' . $prescriptions->count() . ' prescriptions for patient');

            return response()->json([
                'success' => true,
                'data' => $prescriptions,
                'patient' => $patient
            ]);

        } catch (\Exception $e) {
            Log::error('Error fetching patient prescriptions: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch prescriptions'
            ], 500);
        }
    }

    public function getPrescriptionDetails($prescriptionId)
    {
        try {
            $prescription = Prescription::with([
                'medicines.medicine',
                'patient.user',
                'doctor'
            ])->find($prescriptionId);

            if (!$prescription) {
                return response()->json([
                    'success' => false,
                    'message' => 'Prescription not found'
                ], 404);
            }

            Log::info('Prescription details loaded:', [
                'prescription_id' => $prescription->id,
                'medicines_count' => $prescription->medicines->count(),
                'patient_id' => $prescription->patientID,
                'userID' => $prescription->userID,
                'pd_fill_volume' => $prescription->pd_fill_volume,
                'pd_dwell_time' => $prescription->pd_dwell_time
            ]);

            return response()->json([
                'success' => true,
                'data' => $prescription
            ]);

        } catch (\Exception $e) {
            Log::error('Error fetching prescription details: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch prescription details'
            ], 500);
        }
    }

    public function downloadPrescriptionPDF($prescriptionId)
    {
        try {
            $prescription = Prescription::with([
                'medicines.medicine',
                'patient.user',
                'doctor'
            ])->find($prescriptionId);

            if (!$prescription) {
                return response()->json([
                    'success' => false,
                    'message' => 'Prescription not found'
                ], 404);
            }

            // Get doctor's e-signature
            $doctor = $prescription->doctor;
            $doctorLicense = $doctor->Doc_license ?? 'N/A';

            $data = [
                'prescription' => $prescription,
                'medicines' => $prescription->medicines,
                'patient' => $prescription->patient,
                'doctor' => $doctor,
                'doctorLicense' => $doctorLicense,
                'currentDate' => Carbon::now()->format('F d, Y')
            ];

            $pdf = PDF::loadView('prescriptions.pdf', $data);

            return $pdf->download('prescription-' . $prescriptionId . '.pdf');

        } catch (\Exception $e) {
            Log::error('Error generating prescription PDF: ' . $e->getMessage());
            Log::error('Stack trace: ' . $e->getTraceAsString());
            return response()->json([
                'success' => false,
                'message' => 'Failed to generate PDF: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get all patient prescriptions for doctor's view
     */
    public function getAllPatientPrescriptions(Request $request)
    {
        try {
            $search = $request->query('search', '');
            $dateFrom = $request->query('date_from', '');
            $dateTo = $request->query('date_to', '');
            $system = $request->query('system', 'all');

            Log::info('Fetching all patient prescriptions with filters:', [
                'search' => $search,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'system' => $system
            ]);

            $patientsQuery = Patient::with(['user', 'prescriptions.medicines.medicine', 'prescriptions.doctor'])
                ->whereHas('user', function($query) {
                    $query->where('userLevel', 'patient');
                });

            if (!empty($search) && strlen($search) >= 2) {
                $patientsQuery->whereHas('user', function($query) use ($search) {
                    $query->where(DB::raw("CONCAT(first_name, ' ', COALESCE(middle_name, ''), ' ', last_name)"), 'LIKE', "%{$search}%")
                          ->orWhere('hospitalNumber', 'LIKE', "%{$search}%")
                          ->orWhere('legalRepresentative', 'LIKE', "%{$search}%");
                });
            }

            $patients = $patientsQuery->get();

            Log::info('Found ' . $patients->count() . ' patients');

            $patientsWithPrescriptions = [];
            
            foreach ($patients as $patient) {
                $patientPrescriptions = [];
                
                foreach ($patient->prescriptions as $prescription) {
                    if (!empty($dateFrom)) {
                        $prescriptionDate = Carbon::parse($prescription->created_at);
                        $filterDateFrom = Carbon::parse($dateFrom);
                        if ($prescriptionDate->lt($filterDateFrom)) {
                            continue;
                        }
                    }

                    if (!empty($dateTo)) {
                        $prescriptionDate = Carbon::parse($prescription->created_at);
                        $filterDateTo = Carbon::parse($dateTo);
                        if ($prescriptionDate->gt($filterDateTo)) {
                            continue;
                        }
                    }

                    if ($system !== 'all' && $prescription->pd_system !== $system) {
                        continue;
                    }

                    $medicines = [];
                    foreach ($prescription->medicines as $prescriptionMedicine) {
                        $medicines[] = [
                            'medicine_name' => $prescriptionMedicine->medicine->name ?? 'Unknown Medicine',
                            'dosage' => $prescriptionMedicine->dosage,
                            'frequency' => $prescriptionMedicine->frequency,
                            'duration' => $prescriptionMedicine->duration,
                            'instructions' => $prescriptionMedicine->instructions
                        ];
                    }

                    $patientPrescriptions[] = [
                        'id' => $prescription->id,
                        'patientID' => $prescription->patientID,
                        'userID' => $prescription->userID,
                        'doctor_name' => $prescription->doctor ? $prescription->doctor->first_name . ' ' . $prescription->doctor->last_name : 'Unknown Doctor',
                        'additional_instructions' => $prescription->additional_instructions,
                        'pd_system' => $prescription->pd_system,
                        'pd_modality' => $prescription->pd_modality,
                        'pd_total_exchanges' => $prescription->pd_total_exchanges,
                        'pd_fill_volume' => $prescription->pd_fill_volume,
                        'pd_dwell_time' => $prescription->pd_dwell_time,
                        'pd_exchanges' => $prescription->pd_exchanges,
                        'pd_bag_percentages' => $prescription->pd_bag_percentages,
                        'pd_bag_counts' => $prescription->pd_bag_counts,
                        'created_at' => $prescription->created_at,
                        'updated_at' => $prescription->updated_at,
                        'medicines' => $medicines
                    ];
                }

                if (!empty($patientPrescriptions) || (empty($dateFrom) && empty($dateTo) && $system === 'all')) {
                    $patientsWithPrescriptions[] = [
                        'patientID' => $patient->patientID,
                        'userID' => $patient->userID,
                        'name' => trim($patient->user->first_name . ' ' . ($patient->user->middle_name ? $patient->user->middle_name . ' ' : '') . $patient->user->last_name),
                        'hospitalNumber' => $patient->hospitalNumber,
                        'date_of_birth' => $patient->user->date_of_birth,
                        'gender' => $patient->user->gender,
                        'email' => $patient->user->email,
                        'legalRepresentative' => $patient->legalRepresentative,
                        'situationStatus' => $patient->situationStatus,
                        'prescriptions' => $patientPrescriptions
                    ];
                }
            }

            Log::info('Returning ' . count($patientsWithPrescriptions) . ' patients with prescriptions');

            return response()->json([
                'success' => true,
                'prescriptions' => $patientsWithPrescriptions
            ]);

        } catch (\Exception $e) {
            Log::error('Error fetching all patient prescriptions: ' . $e->getMessage());
            Log::error('Stack trace: ' . $e->getTraceAsString());
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch prescriptions: ' . $e->getMessage()
            ], 500);
        }
    }
}