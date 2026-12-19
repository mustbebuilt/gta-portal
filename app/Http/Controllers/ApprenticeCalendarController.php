<?php
namespace App\Http\Controllers;
use App\Support\ApprenticeCalendar as C;
use App\Support\ApprenticeExperience;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
class ApprenticeCalendarController extends Controller
{
 private function capture(Request $r){$d=$r->validate(['from'=>'nullable|date_format:Y-m-d','to'=>'nullable|date_format:Y-m-d']);return C::capture($r->user(),$d['from']??today()->toDateString(),$d['to']??today()->addDays(90)->toDateString());}
 public function index(Request $r){
  $from = is_string($r->query('from')) ? $r->query('from') : today()->toDateString();
  $to = is_string($r->query('to')) ? $r->query('to') : today()->addDays(90)->toDateString();
  try {
   $calendar=$this->capture($r);
   $calendarError = null;
  } catch (ValidationException $e) {
   $a = ApprenticeExperience::profile($r->user());
   $calendarError = collect($e->errors())->flatten()->first() ?: 'Check the calendar date range.';
   $calendar = ['reference' => $a?->reference ?? 'My calendar', 'from' => $from, 'to' => $to, 'captured_at' => now()->toIso8601String(), 'events' => [], 'source_checks' => 0, 'writes_performed' => false];
   return response()->view('calendar.index', compact('calendar', 'calendarError'), 422)->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
  } catch (HttpExceptionInterface $e) {
   if ($e->getStatusCode() !== 422) {
    throw $e;
   }
   $a = ApprenticeExperience::profile($r->user());
   $calendarError = $e->getMessage() ?: 'Choose up to 93 days within one year of today.';
   $calendar = ['reference' => $a?->reference ?? 'My calendar', 'from' => $from, 'to' => $to, 'captured_at' => now()->toIso8601String(), 'events' => [], 'source_checks' => 0, 'writes_performed' => false];
   return response()->view('calendar.index', compact('calendar', 'calendarError'), 422)->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
  }
  return response()->view('calendar.index',compact('calendar','calendarError'))->header('Cache-Control','private, no-store')->header('Referrer-Policy','no-referrer');
 }
 public function download(Request $r){
  $from = is_string($r->query('from')) ? $r->query('from') : today()->toDateString();
  $to = is_string($r->query('to')) ? $r->query('to') : today()->addDays(90)->toDateString();
  try {
   $calendar=$this->capture($r);
  } catch (ValidationException $e) {
   $a = ApprenticeExperience::profile($r->user());
   $calendarError = collect($e->errors())->flatten()->first() ?: 'Check the calendar date range before downloading.';
   $calendar = ['reference' => $a?->reference ?? 'My calendar', 'from' => $from, 'to' => $to, 'captured_at' => now()->toIso8601String(), 'events' => [], 'source_checks' => 0, 'writes_performed' => false];
   return response()->view('calendar.index', compact('calendar', 'calendarError'), 422)->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
  } catch (HttpExceptionInterface $e) {
   if ($e->getStatusCode() !== 422) {
    throw $e;
   }
   $a = ApprenticeExperience::profile($r->user());
   $calendarError = $e->getMessage() ?: 'Choose up to 93 days within one year of today.';
   $calendar = ['reference' => $a?->reference ?? 'My calendar', 'from' => $from, 'to' => $to, 'captured_at' => now()->toIso8601String(), 'events' => [], 'source_checks' => 0, 'writes_performed' => false];
   return response()->view('calendar.index', compact('calendar', 'calendarError'), 422)->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
  }
  return response(C::ics($calendar),200,['Content-Type'=>'text/calendar; charset=UTF-8','Content-Disposition'=>'attachment; filename="GTA-Portal-Dates.ics"','Cache-Control'=>'private, no-store','Referrer-Policy'=>'no-referrer']);
 }
}
