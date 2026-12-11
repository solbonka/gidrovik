<?php

/*
|--------------------------------------------------------------------------
| Интеграция с 1С по OData
|--------------------------------------------------------------------------
|
| Имена сущностей и полей зависят от конфигурации и задаются здесь
| (или через ONEC_* в .env). Точные имена смотрите в $metadata:
|   php artisan onec:metadata
|
*/

return [

    /*
    | Включение интеграции. При false команды onec:* завершатся ошибкой.
    */
    'enabled' => env('ONEC_ENABLED', false),

    /*
    | Выгрузка заказов с сайта в 1С. Импорт при этом продолжает работать.
    */
    'export_enabled' => env('ONEC_EXPORT_ENABLED', true),

    // Базовый URL OData-интерфейса 1С
    // (например http://192.168.9.4/buh/odata/standard.odata/)
    'base_url' => env('ONEC_BASE_URL'),

    'username' => env('ONEC_USERNAME'),
    'password' => env('ONEC_PASSWORD'),

    'timeout' => (int) env('ONEC_TIMEOUT', 60),

    // Проверка SSL-сертификата (для http:// не влияет)
    'verify_ssl' => (bool) env('ONEC_VERIFY_SSL', false),

    /*
    | Имена сущностей OData (EntitySet). Точные имена смотрите в $metadata.
    */

    // Справочник номенклатуры
    'nomenclature_entity' => env('ONEC_NOMENCLATURE_ENTITY', 'Catalog_Номенклатура'),

    // Поля номенклатуры (имена как в OData-ответе)
    'fields' => [
        'ref_key' => 'Ref_Key',
        'name' => 'Description',
        'code' => 'Code',
        'article' => 'Артикул',
        'is_folder' => 'IsFolder',
        'deletion_mark' => 'DeletionMark',
    ],

    // Регистр цен номенклатуры. Записи имеют вид
    // {Recorder, RecordSet: [{Period, ТипЦен_Key, Номенклатура_Key, Цена, ...}]}
    'prices_entity' => env('ONEC_PRICES_ENTITY', 'InformationRegister_ЦеныНоменклатуры'),

    // $select для OData-запросов — только нужные поля (ускоряет выгрузку).
    // Пустое значение — выгружать все поля.
    'nomenclature_select' => env(
        'ONEC_NOMENCLATURE_SELECT',
        'Ref_Key,Description,Code,Артикул,IsFolder,DeletionMark'
    ),

    'prices_select' => env('ONEC_PRICES_SELECT', 'Recorder,RecordSet'),

    // ВАЖНО: без $orderby пагинация 1С нестабильна — страницы пересекаются
    // и записи дублируются. Поле должно быть уникальным и индексируемым.
    'nomenclature_orderby' => env('ONEC_NOMENCLATURE_ORDERBY', 'Code'),
    'prices_orderby' => env('ONEC_PRICES_ORDERBY', 'Recorder'),

    // Имена полей внутри RecordSet
    'price_fields' => [
        'record_set' => 'RecordSet',
        'owner' => 'Номенклатура_Key',
        'price_type' => 'ТипЦен_Key',
        'price' => 'Цена',
        'period' => 'Period',
        'active' => 'Active',
    ],

    // Ref_Key вида цены «Розничная» (Catalog_ТипыЦенНоменклатуры)
    'price_type_ref' => env('ONEC_PRICE_TYPE_REF', '1fa8324d-dcc4-11e8-818b-74d4351c1b4f'),

    // Справочник контрагентов (для поиска по наименованию)
    'counterparty_entity' => env('ONEC_COUNTERPARTY_ENTITY', 'Catalog_Контрагенты'),

    // Справочник договоров контрагентов (для поиска основного договора)
    'contract_entity' => env('ONEC_CONTRACT_ENTITY', 'Catalog_ДоговорыКонтрагентов'),

    // Документ заказа покупателя (для выгрузки заказов с сайта)
    'order_entity' => env('ONEC_ORDER_ENTITY', 'Document_БП_ЗаказПокупателя'),

    // Ref_Key нашей организации (Catalog_Организации) — для выбора договора
    'organization_ref' => env('ONEC_ORGANIZATION_REF', '96cd58e3-dcb6-11e8-818b-74d4351c1b4f'),

    // Ref_Key склада отгрузки (Catalog_Склады)
    'warehouse_ref' => env('ONEC_WAREHOUSE_REF', '8f3e66fe-eebe-11e8-a61d-94c6916710d0'),

    // Ref_Key контрагента сайта. Если пусто — ищется по counterparty_name.
    'counterparty_ref' => env('ONEC_COUNTERPARTY_REF'),

    // Наименование контрагента для поиска (если ref не задан)
    'counterparty_name' => env('ONEC_COUNTERPARTY_NAME'),

    // Ref_Key договора контрагента. Если пусто — ищется автоматически
    // (приоритет: вид договора «с покупателем», наша организация).
    'contract_ref' => env('ONEC_CONTRACT_REF'),

    // Ref_Key ответственного (Catalog_Пользователи) — опционально
    'responsible_ref' => env('ONEC_RESPONSIBLE_REF'),

    // Поля шапки документа заказа
    'order_fields' => [
        'ref_key' => 'Ref_Key',
        'date' => 'Date',
        'due_date' => 'ДатаИсполнения',
        'organization' => 'Организация_Key',
        'counterparty' => 'Контрагент_Key',
        'contract' => 'ДоговорКонтрагента_Key',
        'warehouse' => 'Склад_Key',
        'responsible' => 'Ответственный_Key',
        'comment' => 'Комментарий',
        'total' => 'СуммаДокумента',
        'private_person' => 'ЧастноеЛицо',
        'items' => 'Товары',
    ],

    // Поля табличной части «Товары» документа заказа
    'order_item_fields' => [
        'line_number' => 'LineNumber',
        'nomenclature' => 'Номенклатура_Key',
        'quantity' => 'Количество',
        'price' => 'Цена',
        'amount_no_discount' => 'СуммаБезСкидки',
        'amount' => 'СуммаСоСкидкой',
        'line_uid' => 'УИДСтроки',
    ],

    // Документ продажи в 1С (РеализацияТоваровУслуг) — для импорта
    // продаж вне сайта и списания остатков на сайте.
    'sales_entity' => env('ONEC_SALES_ENTITY', 'Document_РеализацияТоваровУслуг'),

    // Табличная часть «Товары» документа реализации
    'sales_items_entity' => env(
        'ONEC_SALES_ITEMS_ENTITY',
        'Document_РеализацияТоваровУслуг_Товары'
    ),

    // Поля шапки документа реализации
    'sales_fields' => [
        'ref_key' => 'Ref_Key',
        'number' => 'Number',
        'date' => 'Date',
        'posted' => 'Posted',
        'deletion_mark' => 'DeletionMark',
        // Документ-основание (заказ покупателя) — Ref_Key в *_Key поле
        'order_ref' => 'БП_Заказ_Key',
    ],

    // Поля строки ТЧ «Товары» реализации
    'sales_item_fields' => [
        'owner' => 'Ref_Key', // Ref_Key документа-владельца
        'nomenclature' => 'Номенклатура_Key',
        'quantity' => 'Количество',
    ],

    // Сортировка для стабильной пагинации документов реализации
    'sales_orderby' => env('ONEC_SALES_ORDERBY', 'Date'),

    // С какой даты импортировать продажи при первом запуске
    // (если в onec_sales_docs ещё нет записей и --since не задан)
    'sales_since' => env('ONEC_SALES_SINCE'),

    // Документ выпуска продукции (ОтчетПроизводстваЗаСмену) — материалы
    // из ТЧ «Материалы» тоже списываются с остатков сайта.
    'production_enabled' => env('ONEC_PRODUCTION_ENABLED', true),
    'production_entity' => env('ONEC_PRODUCTION_ENTITY', 'Document_ОтчетПроизводстваЗаСмену'),
    'production_items_entity' => env(
        'ONEC_PRODUCTION_ITEMS_ENTITY',
        'Document_ОтчетПроизводстваЗаСмену_Материалы'
    ),
    'production_orderby' => env('ONEC_PRODUCTION_ORDERBY', 'Date'),

    // Локация (id) на сайте, с которой списываются остатки по заказам
    // и по импортированным продажам 1С. Создайте отдельную ячейку/локацию
    // «Интернет-магазин» в админке. Остатки по ней разрешено уходить в минус.
    'order_stock_location_id' => env('ONEC_ORDER_STOCK_LOCATION_ID'),

    /*
    | Склад, с которого продаются товары с сайта (баланс warehouse_stock).
    | Может быть отрицательным — «продано, но не укомплектовано».
    */
    'sale_warehouse_id' => env('ONEC_SALE_WAREHOUSE_ID'),

    /*
    | Приоритетные склады продаж (CSV id через запятую, например "5,4").
    | Списание идёт по порядку: сначала остатки первого склада, потом
    | следующие; каждый отдаёт не больше положительного остатка.
    | Основной склад sale_warehouse_id всегда идёт последним и может
    | уходить в минус — «продано, но не укомплектовано».
    | Пустое значение — только sale_warehouse_id.
    */
    'sale_warehouse_ids' => env('ONEC_SALE_WAREHOUSE_IDS'),

];
