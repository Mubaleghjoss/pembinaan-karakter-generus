<?php

namespace App\Http\Controllers;

use App\Models\Kelas;
use App\Models\KelompokBinaan;
use App\Models\Siswa;
use App\Models\User;
use App\Services\DeskPeople;
use App\Services\PamongAssignmentBoardService;
use App\Support\TargetGrade;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class DeskPeopleController extends Controller
{
    private const PHONE = ['string', 'regex:/^\+?[0-9]{8,15}$/D'];
    private const FILTERS = ['q','kelompok','status','page'];

    public function __construct(private DeskPeople $people) {}

    private function actor(Request $request): User
    {
        $actor = $request->user('web');
        abort_unless($actor?->isActive() && $actor->isAdmin() && !$actor->isLocked()
            && !Auth::guard('siswa')->check() && !Auth::guard('ortu')->check(), 403);
        return $actor;
    }

    private function filters(Request $request): array
    {
        $validator = Validator::make($request->query(), [
            'type'=>['sometimes','string', Rule::in(array_keys(DeskPeople::TYPES))],
            'q'=>'nullable|string|max:120', 'page'=>'sometimes|integer|min:1|max:1000000',
            'kelompok'=>['nullable','string', Rule::in(array_keys(Siswa::kelompokOptions()))],
            'status'=>'nullable|string|in:active,inactive,locked',
            'profile'=>'sometimes|integer|min:1', 'create'=>'sometimes|in:generus',
        ]);
        abort_if($validator->fails(), 422, 'Filter tidak valid.');
        return $validator->validated();
    }

    public function index(Request $request, PamongAssignmentBoardService $board)
    {
        $this->actor($request);
        $filters = $this->filters($request);
        $type = $filters['type'] ?? 'generus';
        $create = isset($filters['create']);
        $profileId = $filters['profile'] ?? null;
        unset($filters['profile'], $filters['create']);
        $filters['type'] = $type;
        $profile = $profileId && !$create ? $this->people->accounts($type)->findOrFail($profileId) : null;
        $extra = $profile ? $this->people->summary($profile, $type) : [];
        if ($create) {
            $extra = [
                'pamongs'=>$board->eligiblePamong()->orderBy('name')->get(['id','name','username']),
                'classes'=>Kelas::where('is_active', true)->orderBy('nama')->get(['id','nama']),
                'groups'=>KelompokBinaan::whereNull('archived_at')->with('pamong:id,name')->orderBy('nama')->get(),
            ];
        }
        return response()->view('desk.people.index', compact('type','filters','create','profile') + $extra + [
            'accounts'=>$this->people->directory($type, $filters), 'types'=>DeskPeople::TYPES,
            'login'=>DeskPeople::LOGIN[$type], 'name'=>DeskPeople::NAME[$type],
            'options'=>Siswa::kelompokOptions(), 'grades'=>TargetGrade::options(),
            'family'=>in_array($type, ['generus','ortu'], true),
        ])->header('Cache-Control', 'private, no-store');
    }

    private function passwordRules(): array
    {
        return ['bail','required','string','min:8','confirmed', function ($field, $value, $fail) {
            if (strlen($value) > 72 || str_contains($value, "\0") || Str::trim($value) !== $value) {
                $fail('Gunakan maksimal 72 bita tanpa spasi awal atau akhir.');
            }
        }];
    }

    public function store(Request $request)
    {
        $login = ['required','string','regex:/^[A-Za-z0-9][A-Za-z0-9._-]{2,49}$/D'];
        return $this->write($request, 'generus', null, [
            'nis'=>[...$login,'max:20'], 'nama'=>'required|string|max:120',
            'tanggal_lahir'=>'required|date_format:Y-m-d|before:today', 'phone'=>['nullable', ...self::PHONE],
            'nama_wali'=>'required|string|max:120', 'phone_wali'=>['required', ...self::PHONE],
            'ortu_username'=>$login, 'password'=>$this->passwordRules(),
            'ortu_password'=>[...$this->passwordRules(),'different:password'],
            'kelompok'=>['required','string', Rule::in(array_keys(Siswa::kelompokOptions()))],
            'school_grade'=>['required','string', Rule::in(array_keys(TargetGrade::options()))],
            'pamong_id'=>'required|integer|min:1', 'kelas_id'=>'nullable|integer|min:1',
            'kelompok_binaan_id'=>'nullable|integer|min:1',
        ], fn ($actor, $data) => $this->people->create($actor, $data)->id);
    }

    public function update(Request $request, string $type, int $id)
    {
        return $this->write($request, $type, $id, [
            'current_username'=>'required|string|max:255', 'name'=>'required|string|max:120',
            'phone'=>['sometimes','nullable', ...self::PHONE],
        ], fn ($actor, $data) => $this->people->edit($actor, $type, $id, $data));
    }

    public function password(Request $request, string $type, int $id)
    {
        return $this->write($request, $type, $id, [
            'current_username'=>'required|string|max:255', 'current_password'=>'required|string|max:4096',
            'password'=>[...$this->passwordRules(), 'different:current_password'],
        ], fn ($actor, $data) => $this->people->setPassword($actor, $type, $id, $data));
    }

    private function write(Request $request, string $type, ?int $id, array $rules, callable $save)
    {
        $actor = $this->actor($request);
        abort_unless(isset(DeskPeople::TYPES[$type]), 404);
        $filters = ['type'=>$type] + array_intersect_key($this->filters($request), array_flip(self::FILTERS));
        $return = $filters + ($id ? ['profile'=>$id] : ['create'=>'generus']);
        // Only accept form body credentials. Never redirect back to arbitrary input URLs or flash request data.
        abort_if($request->isJson(), 415);
        $body = $request->request->all();
        $request->request->replace([]);
        try {
            $data = Validator::make($body, $rules, [
                'required'=>'Kolom :attribute wajib diisi.', 'confirmed'=>'Konfirmasi :attribute tidak sesuai.',
                'different'=>'Gunakan kata sandi yang berbeda.', 'min.string'=>':attribute minimal :min karakter.',
                'regex'=>'Format :attribute tidak valid.', 'before'=>'Tanggal lahir harus sebelum hari ini.',
                'in'=>'Pilihan :attribute tidak valid.', 'max.string'=>':attribute maksimal :max karakter.',
            ], ['password'=>'kata sandi','ortu_password'=>'kata sandi wali','current_password'=>'kata sandi admin',
                'phone'=>'telepon','phone_wali'=>'telepon wali','pamong_id'=>'Pamong','school_grade'=>'rombel','name'=>'nama'])->validate();
            $logins = array_map('strtolower', array_intersect_key($data, array_flip(['nis','ortu_username','current_username'])));
            if (count(array_unique($logins)) !== count($logins)) {
                throw ValidationException::withMessages(['ortu_username'=>'Login wali dan NIS harus berbeda.']);
            }
            foreach (['password','ortu_password'] as $key) {
                if (isset($data[$key]) && in_array(strtolower($data[$key]), $logins, true)) {
                    throw ValidationException::withMessages([$key=>'Kata sandi tidak boleh sama dengan login.']);
                }
            }
            $created = $save($actor, $data);
        } catch (ValidationException $e) {
            return redirect()->route('desk.people', $return)->withErrors($e->errors(), 'people');
        } catch (QueryException $e) {
            $duplicate = $e instanceof UniqueConstraintViolationException || str_contains($e->getMessage(), 'reserved student login');
            if (!$duplicate) abort(503, 'Penyimpanan akun gagal.');
            return redirect()->route('desk.people', $return)->withErrors(['Login sudah digunakan.'], 'people');
        }
        return redirect()->route('desk.people', $filters + ['profile'=>$id ?? $created])
            ->with('people_success', $id ? 'Perubahan disimpan.' : 'Generus dan akun wali berhasil dibuat.');
    }
}
