<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\DeskAttendance;
use App\Services\DeskAttendanceCapture;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class DeskAttendanceController extends Controller
{
    private const SOURCE = ['source'=>'required|string|in:kbm,activity', 'id'=>'required|string|max:36'];
    private const VERSION = ['version'=>'required|string|size:64'];

    public function __construct(private DeskAttendance $desk) {}

    public function callAction($method, $parameters)
    {
        $user = auth('web')->user();
        abort_unless($user instanceof User && $user === request()->user() && $user->isAdmin() && $user->isActive()
            && !$user->isLocked() && !$user->must_change_password && !auth('siswa')->check() && !auth('ortu')->check(), 403);
        try {
            $response = parent::callAction($method, $parameters);
        } catch (HttpExceptionInterface $e) {
            if (request()->expectsJson() || !in_array($e->getStatusCode(), [409,422], true)) {
                throw $e;
            }
            $response = response()->view('desk.attendance.error', ['message'=>$e->getMessage()], $e->getStatusCode());
        }
        return $response->header('Cache-Control', 'private, no-store');
    }

    // Do not flash QR payloads, descriptors or images to the session on validation failure.
    private function input(Request $request, array $rules): array
    {
        $fields = $request->all();
        if (is_int($fields['id'] ?? null)) {
            $fields['id'] = (string) $fields['id'];
        }
        $validator = Validator::make($fields, self::SOURCE + $rules);
        abort_if($validator->fails(), 422, 'Periksa sumber, waktu dan data presensi.');
        return $validator->validated();
    }

    public function index(Request $request)
    {
        if (!$request->hasAny(['source','id'])) {
            $rules = DB::table('desk_attendance_rules')->orderByDesc('updated_at')->simplePaginate(20);
            $rules->getCollection()->transform(function ($rule) {
                [$source, $id] = explode(':', $rule->source_key, 2);
                return ['label'=>strtoupper($source).' · '.$id, 'url'=>route('desk.attendance', compact('source','id'))];
            });
            return response()->view('desk.attendance.index', compact('rules'));
        }
        $data = $this->input($request, ['q'=>'nullable|string|max:60']);
        $session = DB::transaction(fn () => $this->desk->resolve($data['source'], $data['id']));
        $entries = DB::table('desk_attendance_entries as e')->where('e.rule_id', $session['rule']?->id);
        $counts = (clone $entries)->groupBy('status')->selectRaw('status, count(*) as total')->pluck('total', 'status');
        $records = $entries->join('siswa as s', 's.id', '=', 'e.siswa_id')->orderByDesc('e.id')
            ->simplePaginate(25, ['s.nama','e.method','e.status','e.captured_at','e.revision'], 'recap')->withQueryString();
        $q = $data['q'] ?? '';
        $students = $session['live'] && in_array('manual', $session['methods'], true)
            ? $this->desk->roster($session)->whereNotIn('id', DB::table('desk_attendance_entries')
                ->where('rule_id', $session['rule']->id)->select('siswa_id'))
                ->when($q !== '', fn ($query) => $query->where('nama', 'like', '%'.$q.'%'))
                ->orderBy('nama')->orderBy('id')->simplePaginate(20, ['id','nama','nis'], 'roster')->withQueryString() : null;
        $params = array_intersect_key($session, self::SOURCE);
        return response()->view('desk.attendance.index', $session + compact('params','students','counts','records','q')
            + ['labels'=>DeskAttendance::METHODS]);
    }

    public function save(Request $request)
    {
        $data = $this->input($request, self::VERSION + [
            'enabled'=>'required|boolean', 'early'=>'required|integer|between:0,180',
            'late'=>'required|integer|between:0,240', 'after_end'=>'required|integer|between:0,180',
            'methods'=>'required|array|list|min:1|max:3', 'methods.*'=>'required|string|distinct|in:manual,face,qr',
        ]);
        DB::transaction(fn () => $this->desk->configure($this->desk->resolve($data['source'], $data['id']), $data, $request->user()->id), 3);
        return redirect()->route('desk.attendance', array_intersect_key($data, self::SOURCE))->with('success', 'Aturan disimpan.');
    }

    public function capture(Request $request, DeskAttendanceCapture $capture, string $method)
    {
        $data = $this->input($request, self::VERSION + match ($method) {
            'manual'=>['siswa_id'=>'required|integer|min:1'],
            'qr'=>['qr'=>'required|string|max:512','siswa_id'=>'prohibited'],
            'face'=>[
                'siswa_id'=>'prohibited','descriptor'=>'required|array|list|min:32|max:4096','descriptor.*'=>'required|numeric',
                'proof_image'=>'required|string|max:4200000', 'location'=>'required|array:lat,lng,accuracy_meters',
                'location.lat'=>'required|numeric|between:-90,90', 'location.lng'=>'required|numeric|between:-180,180',
                'location.accuracy_meters'=>'required|numeric|between:0.1,100000',
            ],
        });
        $message = $capture->record($data, $method, $request->user()->id);
        return $request->expectsJson() ? response()->json(['success'=>true,'message'=>$message])
            : redirect()->route('desk.attendance', array_intersect_key($data, self::SOURCE))->with('success', $message);
    }
}
