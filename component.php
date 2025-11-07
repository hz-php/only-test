<?php
if (!defined("B_PROLOG_INCLUDED") || B_PROLOG_INCLUDED !== true)
    die();

use Bitrix\Main\Loader;
use Bitrix\Main\Type\DateTime;
use Bitrix\Highloadblock\HighloadBlockTable;
use Bitrix\Main\Entity;

class CarAvailabilityComponent extends CBitrixComponent
{
    // Константы — поменяйте на ваши ID
    const IBLOCK_ID_CARS = 10;       // ID IBlock "cars"
    const IBLOCK_ID_BOOKINGS = 11;   // ID IBlock "car_bookings"
    const HL_COMFORT_ID = 1;         // HL ID: ComfortCategories
    const HL_POSITIONS_ID = 2;       // HL ID: Positions
    const USER_POSITION_FIELD = 'UF_POSITION'; // поле пользователя, где хранится ID позиции (HL ID)

    public function onPrepareComponentParams($arParams)
    {
        $result = array(
            'CACHE_TIME' => isset($arParams['CACHE_TIME']) ? (int) $arParams['CACHE_TIME'] : 3600,
            // Надо дать возможность переопределить ID через параметры компонента
            'IBLOCK_CARS' => isset($arParams['IBLOCK_CARS']) ? (int) $arParams['IBLOCK_CARS'] : static::IBLOCK_ID_CARS,
            'IBLOCK_BOOKINGS' => isset($arParams['IBLOCK_BOOKINGS']) ? (int) $arParams['IBLOCK_BOOKINGS'] : static::IBLOCK_ID_BOOKINGS,
            'HL_COMFORT' => isset($arParams['HL_COMFORT']) ? (int) $arParams['HL_COMFORT'] : static::HL_COMFORT_ID,
            'HL_POSITIONS' => isset($arParams['HL_POSITIONS']) ? (int) $arParams['HL_POSITIONS'] : static::HL_POSITIONS_ID,
        );
        return $result;
    }

    public function executeComponent()
    {
        global $USER;
        if (!Loader::includeModule('iblock')) {
            throw new \Exception('Module iblock not installed');
        }
        Loader::includeModule('highloadblock');

        // Получаем и валидируем GET-параметры
        $rawStart = $this->request->getQuery('start');
        $rawEnd = $this->request->getQuery('end');

        if (empty($rawStart) || empty($rawEnd)) {
            $this->arResult['ERROR'] = 'Не указаны параметры start или end';
            $this->includeComponentTemplate();
            return;
        }

        // Преобразуем в DateTime Bitrix (предполагаем вход в формате, понятном strtotime)
        $tsStart = strtotime($rawStart);
        $tsEnd = strtotime($rawEnd);

        if ($tsStart === false || $tsEnd === false || $tsEnd <= $tsStart) {
            $this->arResult['ERROR'] = 'Неверный формат дат или end <= start';
            $this->includeComponentTemplate();
            return;
        }

        // Bitrix дата в формате 'd.m.Y H:i:s'
        $startDate = date('d.m.Y H:i:s', $tsStart);
        $endDate = date('d.m.Y H:i:s', $tsEnd);

        $this->arResult['REQUEST'] = [
            'START' => $startDate,
            'END' => $endDate,
            'TS_START' => $tsStart,
            'TS_END' => $tsEnd
        ];

        // Получаем текущего пользователя
        if (!$USER->IsAuthorized()) {
            $this->arResult['ERROR'] = 'Пользователь не авторизован';
            $this->includeComponentTemplate();
            return;
        }
        $userId = (int) $USER->GetID();

        // Получаем позицию пользователя (пример: поле доп. профиля UF_POSITION хранит ID HL Positions)
        $dbUser = CUser::GetByID($userId);
        $arUser = $dbUser->Fetch();
        $positionId = isset($arUser[static::USER_POSITION_FIELD]) && (int) $arUser[static::USER_POSITION_FIELD] > 0
            ? (int) $arUser[static::USER_POSITION_FIELD]
            : null;

        // Получаем список доступных категорий для этой позиции
        $allowedCategoryIds = $this->getAllowedComfortCategoriesForPosition($positionId, $this->arParams['HL_POSITIONS']);

        // Если ограничений нет — допускаем все категории (пустой массив означает "все")
        // Получим список автомобилей: либо по категориям, либо все доступные
        $carFilter = ['IBLOCK_ID' => $this->arParams['IBLOCK_CARS'], 'ACTIVE' => 'Y'];
        if (!empty($allowedCategoryIds)) {
            // Предполагаем, что свойство COMFORT_CATEGORY хранит ID из HL или значение — укажите PROPERTY_CODE точный
            $carFilter['PROPERTY_COMFORT_CATEGORY'] = $allowedCategoryIds;
        }

        $arSelect = ['ID', 'NAME', 'PROPERTY_MODEL', 'PROPERTY_COMFORT_CATEGORY', 'PROPERTY_DRIVER', 'PROPERTY_PLATE', 'PROPERTY_STATUS'];

        $ob = CIBlockElement::GetList(['SORT' => 'ASC'], $carFilter, false, false, $arSelect);
        $cars = [];
        $carIds = [];
        while ($row = $ob->Fetch()) {
            $carId = (int) $row['ID'];
            $cars[$carId] = $row;
            $carIds[] = $carId;
        }

        // Если нет машин — вернуть пустой список
        if (empty($carIds)) {
            $this->arResult['CARS'] = [];
            $this->includeComponentTemplate();
            return;
        }

        // Найдём бронирования, которые **перекрывают** [start, end]
        // Условие перекрытия: booking.START <= end && booking.END >= start
        $bookingFilter = [
            'IBLOCK_ID' => $this->arParams['IBLOCK_BOOKINGS'],
            'ACTIVE' => 'Y',
            'PROPERTY_CAR' => $carIds,
            '<=PROPERTY_START' => $endDate,
            '>=PROPERTY_END' => $startDate,
            // Не учитываем отменённые брони
            '!=PROPERTY_STATUS' => 'CANCELLED'
        ];

        $resBookings = CIBlockElement::GetList([], $bookingFilter, false, false, ['ID', 'PROPERTY_CAR', 'PROPERTY_START', 'PROPERTY_END', 'PROPERTY_STATUS']);
        $blockedCarIds = [];
        while ($b = $resBookings->Fetch()) {
            $blockedCarIds[(int) $b['PROPERTY_CAR_VALUE']] = true;
        }

        // Формируем итоговый список свободных автомобилей (изначально — все, кроме заблокированных)
        $freeCars = [];
        foreach ($cars as $id => $car) {
            if (isset($blockedCarIds[$id]))
                continue;
            $freeCars[] = [
                'ID' => $id,
                'NAME' => $car['NAME'],
                'MODEL' => $car['PROPERTY_MODEL_VALUE'],
                'COMFORT_CATEGORY' => $car['PROPERTY_COMFORT_CATEGORY_VALUE'],
                'DRIVER' => $car['PROPERTY_DRIVER_VALUE'],
                'PLATE' => $car['PROPERTY_PLATE_VALUE'],
                'STATUS' => $car['PROPERTY_STATUS_VALUE']
            ];
        }

        // Для удобства — подтянем данные водителей и названия категорий
        $this->enrichCarsData($freeCars);

        $this->arResult['CARS'] = $freeCars;
        $this->arResult['COUNT'] = count($freeCars);

        $this->includeComponentTemplate();
    }

    /**
     * Возвращает массив ID comfort категорий, разрешённых для позиции.
     * Если $positionId == null или позиции нет — вернуть [] (т.е. "все")
     *
     * @param int|null $positionId
     * @param int $hlPositionsId
     * @return array
     * @throws \Bitrix\Main\SystemException
     */
    protected function getAllowedComfortCategoriesForPosition($positionId, $hlPositionsId)
    {
        if (empty($positionId)) {
            return [];
        }

        // Получаем данные HL-блока
        $hlBlock = HighloadBlockTable::getById($hlPositionsId)->fetch();
        if (!$hlBlock) {
            return [];
        }

        // Компилируем ORM-сущность HL-блока
        $entity = HighloadBlockTable::compileEntity($hlBlock);
        $entityDataClass = $entity->getDataClass();

        // Достаём запись по позиции пользователя
        $rs = $entityDataClass::getList([
            'filter' => ['ID' => $positionId],
            'select' => ['ID', 'UF_ALLOWED_CATEGORIES']
        ]);

        $allowed = [];
        if ($row = $rs->fetch()) {
            if (!empty($row['UF_ALLOWED_CATEGORIES'])) {
                // UF_ALLOWED_CATEGORIES может быть множественным полем (array) или сериализованной строкой
                if (is_array($row['UF_ALLOWED_CATEGORIES'])) {
                    $allowed = array_map('intval', $row['UF_ALLOWED_CATEGORIES']);
                } elseif (is_string($row['UF_ALLOWED_CATEGORIES'])) {
                    // На случай хранения в строковом формате через запятую
                    $allowed = array_map('intval', explode(',', $row['UF_ALLOWED_CATEGORIES']));
                }
            }
        }

        // Убираем нули и пустые значения
        $allowed = array_filter($allowed, static function ($v) {
            return $v > 0;
        });

        return array_values($allowed);
    }

    /**
     * Подтягивает дополнительные данные для записи cars:
     * драйвер (название и телефон), comfort category name и модель.
     *
     * Можете адаптировать к реальной структуре HL / IBlock.
     *
     * @param array $cars
     * @return void
     * @throws \Bitrix\Main\SystemException
     */
    protected function enrichCarsData(array &$cars): void
    {
        if (empty($cars)) {
            return;
        }

        $driverIds = [];
        $categoryIds = [];
        $modelIds = [];

        foreach ($cars as $c) {
            if (!empty($c['DRIVER'])) {
                $driverIds[] = (int) $c['DRIVER'];
            }
            if (!empty($c['COMFORT_CATEGORY'])) {
                $categoryIds[] = (int) $c['COMFORT_CATEGORY'];
            }
            if (!empty($c['MODEL'])) {
                $modelIds[] = (int) $c['MODEL'];
            }
        }

        $driverIds = array_unique($driverIds);
        $categoryIds = array_unique($categoryIds);
        $modelIds = array_unique($modelIds);

        // --- ВОДИТЕЛИ ---
        $drivers = [];
        $HL_DRIVERS_ID = 3; // ID HL-блока водителей

        if (!empty($driverIds)) {
            $hl = HighloadBlockTable::getById($HL_DRIVERS_ID)->fetch();
            if ($hl) {
                $entity = HighloadBlockTable::compileEntity($hl);
                $entityDataClass = $entity->getDataClass();

                $rs = $entityDataClass::getList([
                    'filter' => ['ID' => $driverIds],
                    'select' => ['ID', 'UF_NAME', 'UF_PHONE']
                ]);

                while ($r = $rs->fetch()) {
                    $drivers[(int) $r['ID']] = $r;
                }
            }
        }

        // --- КАТЕГОРИИ КОМФОРТА ---
        $categories = [];
        if (!empty($categoryIds)) {
            $hl = HighloadBlockTable::getById($this->arParams['HL_COMFORT'])->fetch();
            if ($hl) {
                $entity = HighloadBlockTable::compileEntity($hl);
                $entityDataClass = $entity->getDataClass();

                $rs = $entityDataClass::getList([
                    'filter' => ['ID' => $categoryIds],
                    'select' => ['ID', 'UF_NAME', 'UF_CODE']
                ]);

                while ($r = $rs->fetch()) {
                    $categories[(int) $r['ID']] = $r;
                }
            }
        }

        // --- МОДЕЛИ ---
        $models = [];
        if (!empty($modelIds)) {
            $res = CIBlockElement::GetList(
                [],
                ['IBLOCK_ID' => 12, 'ID' => $modelIds],
                false,
                false,
                ['ID', 'NAME']
            );
            while ($m = $res->Fetch()) {
                $models[(int) $m['ID']] = $m['NAME'];
            }
        }

        // --- СБОР ДАННЫХ В РЕЗУЛЬТАТ ---
        foreach ($cars as &$c) {
            $did = (int) $c['DRIVER'];
            $cid = (int) $c['COMFORT_CATEGORY'];
            $mid = (int) $c['MODEL'];

            $c['DRIVER_INFO'] = $drivers[$did] ?? null;
            $c['COMFORT_CATEGORY_NAME'] = $categories[$cid]['UF_NAME'] ?? null;
            $c['MODEL_NAME'] = $models[$mid] ?? null;
        }
        unset($c);
    }
}
