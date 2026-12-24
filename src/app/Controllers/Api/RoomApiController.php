<?php
// app/Controllers/Api/RoomApiController.php - REST API ресурса «помещения» (/api/rooms).

declare(strict_types=1);

namespace App\Controllers\Api;

use App\Models\RoomRepository;
use App\Models\BookingRepository;
use App\Models\CachedRoomRepository;
use App\Core\Cache;

final class RoomApiController
{
    private RoomRepository $rooms;
    private BookingRepository $bookings;

    public function __construct()
    {
        $this->rooms = new CachedRoomRepository();
        $this->bookings = new BookingRepository();
    }

    // GET /api/rooms
    public function index(): void
    {
        if (isset($_GET['starts_at']) || isset($_GET['ends_at'])) {
            $start = $_GET['starts_at'] ?? null;
            $end = $_GET['ends_at'] ?? null;
            if (!valid_period($start,$end)) json_error('Укажите правильный период', 422);
            json_response($this->rooms->available($start,$end));
        }
        json_response($this->rooms->all());
    }

    // GET /api/rooms/2
    public function show(string $id): void
    {
        $room = (ctype_digit($id) ? $this->rooms->find(api_id($id)) : null);
        if ($room === null) {
            json_error('Помещение не найдено', 404);
        }
        json_response($room);
    }

    // GET /api/rooms/2/bookings - вложенный ресурс: заявки помещения
    public function bookings(string $id): void
    {
        if ((ctype_digit($id) ? $this->rooms->find(api_id($id)) : null) === null) {
            json_error('Помещение не найдено', 404);
        }
        $roomId = api_id($id);
        $limit = filter_var($_GET['limit'] ?? 50, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>200]]);
        $offset = filter_var($_GET['offset'] ?? 0, FILTER_VALIDATE_INT, ['options'=>['min_range'=>0,'max_range'=>2147483647]]);
        if ($limit === false || $offset === false) json_error('Лимит от 1 до 200, смещение от 0', 422);
        $version = Cache::version('bookings:v');
        $page = Cache::remember("room:$roomId:page:$version:$limit:$offset", 30, fn()=>[
            'total'=>$this->bookings->roomCount($roomId),
            'rows'=>$this->bookings->roomPage($roomId, $limit, $offset),
        ]);
        header('X-Total-Count: ' . $page['total']);
        json_response($page['rows']);
    }

    // POST /api/rooms
    public function store(): void
    {
        require_role('admin');
        $data = json_input();
        $errors = $this->validate($data);
        if ($errors) {
            json_error('Ошибка проверки данных', 422, $errors);
        }

        $room = $this->rooms->add($this->clean($data));
        $this->invalidate();
        header('Location: /api/rooms/' . $room['id']);
        \App\Core\Events::log('room_created','Новое помещение',['entity_type'=>'room','entity_id'=>$room['id']]);
        json_response($room, 201);
    }

    // PUT или PATCH /api/rooms/2
    public function update(string $id): void
    {
        require_role('admin');
        $room = (ctype_digit($id) ? $this->rooms->find(api_id($id)) : null);
        if ($room === null) {
            json_error('Помещение не найдено', 404);
        }

        $data = json_input();
        if ($_SERVER['REQUEST_METHOD'] === 'PATCH') {
            $data += $room;
        }
        $errors = $this->validate($data);
        if ($errors) {
            json_error('Ошибка проверки данных', 422, $errors);
        }

        $updated = $this->rooms->update($room['id'], $this->clean($data));
        $this->invalidate();
        if ($updated === null) json_error('Помещение не найдено', 404);
        if (config('search')['enabled']) \App\Jobs\Jobs::dispatch('search_index',['room_id'=>$updated['id']]);
        \App\Core\Events::log('room_updated','Правка помещения',['entity_type'=>'room','entity_id'=>$updated['id']]);
        json_response($updated);
    }

    // DELETE /api/rooms/2
    public function destroy(string $id): void
    {
        require_role('admin');
        if ((ctype_digit($id) ? $this->rooms->find(api_id($id)) : null) === null) {
            json_error('Помещение не найдено', 404);
        }
        if ($this->bookings->roomHasBookings(api_id($id))) {
            // Нельзя удалить проект, у которого есть задачи: 409 Conflict («конфликт с текущим состоянием»)
            json_error('У помещения есть заявки', 409);
        }
        if (!$this->rooms->delete(api_id($id))) json_error('Помещение не найдено', 404);
        \App\Core\Events::log('room_deleted','Удаление помещения',['entity_type'=>'room','entity_id'=>api_id($id)]);
        $this->invalidate();
        no_content();
    }

    private function invalidate(): void
    {
        Cache::bump('rooms:v');
        Cache::bump('report:v');
    }

    private function clean(array $data): array
    {
        return [
            'name'       => trim($data['name']),
            'description' => $data['description'] ?? null,
            'capacity' => $data['capacity'],
            'floor' => $data['floor'],
        ];
    }

    private function validate(array $data): array
    {
        $errors = [];
        if (!is_string($data['name'] ?? null) || mb_strlen(trim($data['name'])) < 3 || mb_strlen(trim($data['name'])) > 120) {
            $errors['name'] = 'Название - не короче 3 символов';
        }
        if (isset($data['description']) && !is_string($data['description'])) {
            $errors['description'] = 'Описание должно быть строкой';
        }
        if (!valid_id($data['capacity'] ?? null)) $errors['capacity'] = 'Укажите положительную вместимость';
        if (!is_int($data['floor'] ?? null) || $data['floor'] < -32768 || $data['floor'] > 32767) $errors['floor'] = 'Укажите целый этаж';
        return $errors;
    }
}
