---
description: "天気を使った目安の当たり外れの記録のタスク"
---

# Tasks: 天気を使った目安の当たり外れの記録

**Input**: [spec.md](spec.md)、[plan.md](plan.md)、[research.md](research.md)、[data-model.md](data-model.md)、[contracts/commands.md](contracts/commands.md)、[quickstart.md](quickstart.md)

**Tests**: 含める（`CLAUDE.md` §9、§11）。テストを先に書き、失敗を確かめてから実装する。外部の API は呼ばない（天気は `StubWeatherProvider` など既存の fake を使う）。架空の値には「テスト専用」と明記し、本番のパスに置かない。

**ユーザーストーリー**: この spec に利用者向けのストーリーはない。運営者のストーリーが 1 つ。
- **US1（運営者）**: 前日に出した目安の段階ごとに、実際の欠航が合っていたかを、`app:outlook:status` で確かめられる。結果は画面に出さない。

## 全体の約束
- **本番のフラグ（`OUTLOOK_ACCURACY_ENABLED`）は、PR 1・PR 2 の時点では空だった。** どの PR をマージしても本番の動作は変わらなかった。有効化と、検証記録への記録は、PR に含めず、運営者の作業（T022）として 2026-12-18 18:21 ごろに行った。
- **許諾は未確認**（検証記録 §11.12）。便名・便ごとの状態・日ごとの結果を保存するコードを書かない。保存先の全項目は [data-model.md](data-model.md) のとおりとし、項目を足さない。
- [research.md](research.md) の Open 1〜5 は、2026-12-18 に運営者が決定した（Open 1：保持時間を過ぎた控えも数える。Open 2〜5：推奨どおり）。有効化は T022。取得時刻の列は足さない。計画（`plan.md`）の確認は、PR #119 の merge の指示を、内容への異議なしとみなす（`spec.md`）。
- ログに、便名・段階・件数の中身を出さない。例外のクラスとコードだけを出す。
- 1 つのタスクを終えるごとに（T007 と T008 は続けて行い、一緒に緑にする） `php bin/phpunit`、`vendor/bin/phpstan analyse --memory-limit=1G`、`vendor/bin/php-cs-fixer fix --dry-run --diff`、`composer lint` を通す。`php@8.4`（8.4.28）を PATH に置く。phpunit は `config/reference.php` を書き換えるので戻す。この Mac では日本語の Functional テスト 7 件が文字化けで失敗する（CI は通る）。
- PR の前に `audit`、レビューの前に `spec-reviewer` と `tech-reviewer`（CLAUDE.md §0）。

## PR の区切り
| PR | タスク | 内容 |
| --- | --- | --- |
| 1 | T002〜T009（T001 は T014 の前まで） | 設定・テーブル・Repository・purge（まだ何も呼ばれない） |
| 2 | T010〜T021 | 控えを残す（ロックの中）・足す・消す、status の表、告知、deploy.md（US1） |
| — | T022 | 運営者の作業：有効化の記録（コードの PR ではない） |

## Phase 1: 事前の確認

- [X] T001 本番の `tkn.db` の journal_mode を、読み取りだけで確かめ（`docs/deploy.md` の `dc exec` で `sqlite3` の `PRAGMA journal_mode`。データの中身は出さない）、busy timeout は**アプリの接続で**確かめる（`bin/console dbal:run-sql 'PRAGMA busy_timeout'` など。`sqlite3` の CLI の値はアプリの値と別物）。結果を `research.md` の R4b の「未確認」に書く。確かめる基準：**ロックで直列にならない書き手（時刻表の同期など）と控えの書き込みが重なったときに、失うのが控えだけか**。月ごとの集計や運航情報が失われうるなら、運営者に相談してから進める（plan「控えの書き込みと数えの競合」）

## Phase 2: 基盤（PR 1。これが済むまで US1 は始めない）

- [X] T002 [P] `OutlookStageScale::fingerprint(): ?string` を `src/Domain/Outlook/OutlookStageScale.php` に足す。`stageFor` が使う**検証済みの数値を正規化して**作る（例 `0.02-0.05`）。無効な設定は `null`。**下限（`OUTLOOK_MIN_FLIGHTS`）は含めない**（R3）。先に `tests/Unit/Domain/Outlook/OutlookStageScaleFingerprintTest.php`：`0.05` と `0.050` が同じ値、低と高が違えば違う値、無効な設定は `null`
- [X] T003 マイグレーション `migrations/Version2026XXXXXXXXXX.php`（日時は作成時に付ける）。`outlook_stage_note`：`service_date DATE NOT NULL`、`direction VARCHAR(16) NOT NULL`、`stage VARCHAR(8) NOT NULL`、`scheme VARCHAR(32) NOT NULL`、`scale VARCHAR(32) NOT NULL`、主キー `(service_date, direction)`、`CHECK (stage IN ('few','some','many'))`。`outlook_accuracy_count`：`scheme VARCHAR(32)`、`scale VARCHAR(32)`、`year_month VARCHAR(7)`、`direction VARCHAR(16)`、`stage VARCHAR(8)`、`scheduled_flights INTEGER`、`cancelled_flights INTEGER`、`counted_days INTEGER`（すべて NOT NULL）、主キー `(scheme, scale, year_month, direction, stage)`、`CHECK (scheduled_flights >= 0 AND cancelled_flights >= 0 AND cancelled_flights <= scheduled_flights AND counted_days >= 0 AND stage IN ('few','some','many'))`。`down()` は両方を `DROP`。`migrations/Version20261214030000.php` の形に合わせる
- [X] T004 [P] Entity `src/Infrastructure/Persistence/Doctrine/Entity/OutlookStageNote.php` と `OutlookAccuracyCount.php`（スキーマ記述のみ。`OutlookWeatherCount` と同じ形。書き込みは DBAL）。`service_date` の型は `OutlookDailyCount`（`Types::DATE_IMMUTABLE`）の形に合わせる。T003 と列・長さ・主キーを一致させる（`doctrine:schema:validate` で確かめる）。**`DoctrineTimetableDataPurger::ENTITIES` への追加も、ここで行う**（追加しないと `PurgeTimetableDataCommandTest::testEveryMappedEntityIsPurged` が落ちるため）
- [X] T005 [P] DTO `src/Application/DTO/StageNote.php`（日付・方向・段階・scheme・scale）と `AccuracyCount.php`（年月・方向・段階・日数・予定便数・欠航便数。scheme・scale は持たせ、status で行を分ける）
- [X] T006 [P] `AccuracySwitch`（`src/Application/Outlook/AccuracySwitch.php`）：`'1' === $enabled` かつ `OutlookVisibility::isVisible()` かつ天気の機能（`WeatherSwitch`）が有効、のときだけ有効（plan「設計の要点」5）。`config/services.yaml` に `OUTLOOK_ACCURACY_ENABLED`（既定は空）と、`AccuracySwitch` のサービス定義（`$enabled: '%env(OUTLOOK_ACCURACY_ENABLED)%'`。`string` は autowire で解決できない）、`.env`・`.env.test`・`phpunit.dist.xml`・`compose.prod.yml` に足す。先に `tests/Unit/Application/Outlook/AccuracySwitchTest.php`：空・`1` 以外は無効、`/outlook` を出す条件を満たさないと無効、天気が無効だと無効
- [X] T007 `OutlookRepositoryInterface` に足す：控えの保存（`(日付, 方向)` で上書き。`ON CONFLICT DO UPDATE` か、同じトランザクションの delete と insert）、`(日付, 方向)` の控えを消す、`service_date < 今日` の控えがあるかの確認、それらを消す、控えの行数、集計の読み取り（`AccuracyCount` のリスト）。`addDay` に `bool $recordAccuracy = false` を足す（005 の `$recordDay` と同じ形）。**`hasAccuracyRecords()`（集計・控えのどちらかに行があるか。FR-007 の告知の判定用。005 の `hasDailyRecords()` と同じ形）**も足す。`tests/Support/InMemoryOutlookRepository.php` も更新する：(a) 書き込みの回数を数える、(b) `$recordAccuracy` が true のとき、控えを引いて `scheme`・`scale`・段階の行に足し、控えを消す、(c) 控えの消去だけを失敗させる仕組み、(d) `purgeWeather()`・`purgeAll()` で控えと段階の集計も消す、(e) `hasAccuracyRecords()`。**T007 と T008 は続けて行い、一緒に緑にする**（インターフェースだけ足した状態では、コンテナが作れずテスト全体が落ちる）
- [X] T008 `DoctrineOutlookRepository` に T007 を実装する。`addDay`：`$recordAccuracy` が true で、その日・方向の控えがあれば、控えの `scheme`・`scale` の行に予定便数・欠航便数・1 日を足し、控えを消す。**savepoint（入れ子の `transactional`）の中**で行い、**005 の `$recordDay` の savepoint とは別にする**（片方の失敗がもう片方を消さないことをテストする）。失敗は例外のクラスとコードだけをログに出して、月ごと・天気の区分ごとの集計は確定させる（FR-006）。`$recordAccuracy` が false のときは何も足さず、控えも触らない。`year_month` は**対象日（JST の service_date）の年月**。先に `tests/Integration/Infrastructure/Persistence/Doctrine/DoctrineOutlookRepositoryAccuracyTest.php`：足す・消す、同じ日・方向の控えの上書き、控えがなければ足さない（FR-003）、月末の日（01-31）が対象日の月の行に足される、`scheme`・`scale` が違う行は足し合わせない（FR-001）、`$recordAccuracy` が false なら足さない、savepoint の失敗をトリガーで起こしても月ごとの集計は確定する（既存の `DoctrineOutlookRepositoryTest` と同じ方法）、二重に足されない（`last_counted_date` のガード）。既存の `testNoColumnHoldsAFlightOrAStatus`（`DoctrineOutlookRepositoryTest.php`）の列の許可リストに、2 テーブルの列を足す（FR-002：項目を足さない）
- [X] T009 削除（FR-005）：`purgeWeather()` を、3 テーブル（天気の区分・段階の集計・控え）を `transactional` で囲んで消す形にする。`purgeAll()` に 2 テーブルを足す。`DoctrineTimetableDataPurger::ENTITIES` に 2 つの Entity を足す（既存の `testEveryMappedEntityIsPurged` が漏れを検出する）。`PurgeOutlookCommand`（`src/Command/PurgeOutlookCommand.php`）のオプションの説明（"Deletes only the counts by weather category"）と完了メッセージを、段階の集計・控えも消すことが分かる文に直す。出力にテーブルごとの削除行数が 2 行増えることは、`tests/Integration/Command/OutlookCommandsTest.php` で確かめる（`PurgeOutlookCommandTest` は Repository を mock にしているので確かめられない）。`--weather-only` は、天気の区分そのものではない、段階の当たり外れの集計と控えも消す（名前と中身がずれるが、既存のオプションなので名前は変えず、出力と deploy.md に明記する）。先に `DoctrineOutlookRepositoryAccuracyTest` に追加し、**壊れる既存テストを直す**：`tests/Integration/Infrastructure/Persistence/Doctrine/DoctrineOutlookRepositoryFileTest.php`（テーブルを手で CREATE している。2 テーブルと、`purgeAll()` の期待値の配列）、`DoctrineOutlookRepositoryTest.php`（`purgeAll()`・`purgeWeather()` の戻り値の `assertSame`）

**PR 1 の確認**: 本番のフラグは空のまま、何も呼ばれない。`php bin/console doctrine:migrations:migrate` が通り、`doctrine:schema:validate` が通る。

## Phase 3: US1 運営者が当たり外れを確かめられる（PR 2）

**Goal**: 前日に出した段階が控えられ、日の終わりの数えで集計に足され、`app:outlook:status` で見られる。

**Independent Test**: [quickstart.md](quickstart.md) の 1（自動テスト）と 2（手元の確認）。

### テスト（先に書き、失敗を確かめる）

- [X] T010 [P] [US1] `tests/Unit/Application/UseCase/RefreshWeatherForecastAccuracyTest.php`（既存の `RefreshWeatherForecastTest` と同じ場所。fake を使う）：予報を保存した後、`AccuracySwitch` が有効なときだけ、翌日の出発・到着の段階を控える。段階が `null` の方向は控えず、以前の控えがあれば消す（FR-003）。「翌日」は `ServiceDate`（JST）で引く（`days` の添字ではない）。JST の日付の境目（15:00 UTC の前後）で「翌日」が正しい。無効のとき、`/outlook` を出す条件を満たさないとき、`OutlookSwitch` が off のときは控えない。控えの書き込みは `OperationLockInterface::runExclusively` の中で行い、天気の取得はロックの外（`PassThroughOperationLock` と、ロック内外を記録する fake で確かめる）。控えの失敗は `execute()` の戻り値と終了コードに影響しない。**ロックの方式は変えない**（`SymfonyOperationLock` は待つロックで、取れないのは例外のときだけ）。**`runExclusively` が例外を投げたときは控えず（次の 3 時間後に再試行）、エラーログにクラスとコードだけを出す**（テストは例外を投げる fake を使う）。控えの失敗で `/outlook` の表示が変わらない（FR-006）。**天気の取得・保存が失敗したときは、既存の控えを消さない**（spec の (a)）。段階が `null` になった方向は、以前の控えを消す（(b)）。`AccuracySwitch` が無効なら、書き込みも消去もしない（(c)）
- [X] T011 [P] [US1] `tests/Unit/Application/Outlook/CountClosedDaysAccuracyTest.php`（既存の `CountClosedDays*Test` と同じ場所）：有効なとき、昨日の控えが集計に足されてから消える（消去が `count()` より先に動かない）。`CountClosedDays` が `AccuracySwitch` の結果を `addDay` に渡す。無効にした後に残った控えは、足されずに消える。**天気の保持時間が過ぎた状態でも、前日の控えは `addDay` で数えられる**（Open 1。`CountClosedDays` は天気の保持時間を見ずに控えを使う）。過ぎた日の控え（`service_date < 今日`）は、`count()` が例外を投げても、`OutlookSwitch` が off のときも、欠航の定義が空のときも、片方の方向だけ数えられた日（`SkipReason`）でも消える。消す行がないときは書かない（書き込みの回数を `InMemoryOutlookRepository` で数える）。ログに段階・件数の中身が出ない
- [X] T012 [P] [US1] `tests/Integration/Command/OutlookStatusCommandAccuracyTest.php`：有効または集計の行があるときだけ、`Accuracy record`・`Stage notes waiting`（行数だけ。日付・段階は出さない）と、段階ごとの表（年月・方向・段階・日数・予定便数・欠航便数・欠航の割合）、方向・段階・境目の組ごとの全期間の合計の行が出る。別の境目の行は別の行になる。既存の出力は変わらない（[contracts/commands.md](contracts/commands.md)）
- [X] T013 [P] [US1] （FR-007）`tests/Functional/` に、`/about`・`/sources` の告知が、`daily_record` × accuracy の 4 通りで切り替わること（有効のとき、または行が残っているとき（読み取りに失敗したときも残っているものとみなす）に新しい文が出る。無効で行も残っていないときは今の文言のまま。無効でも行が残っていれば出る。読み取りに失敗したときも出る）。`/about` と `/sources` の両方で確かめる。`/outlook` の表示は変わらない。**文案は運営者承認済み（2026-12-18）。以下は承認前の扱い（記録）：承認前は、テストの文言を仮に置き、PR で運営者に見せる。仮の文言のまま PR 2 を merge してよい（フラグが空で、行も残っていないので表示されない。**ただし DB の読み取りに失敗したときは、FR-007 のとおり、残っているものとみなして仮の文案が出る**。運営者が PR でこれを受け入れた場合に限る）。承認後に差し替える。承認は有効化の条件（T022）**

### 実装

- [X] T014 [US1] **（`research.md` Open 1 は決定済み：保持時間を過ぎた控えも数える。spec の追記は書き換え済み。着手してよい）** `RefreshWeatherForecast`（`src/Application/UseCase/RefreshWeatherForecast.php`）：予報の保存に成功した後、`AccuracySwitch` が有効なら、`GetWeatherOutlook::execute()` の結果から**翌日（`ServiceDate`で引く）**の出発・到着の段階を取り、`OperationLockInterface::runExclusively` の中で控える（T007 の保存）。`scheme` は `WeatherCategoryScheme::fingerprint()`、`scale` は `OutlookStageScale::fingerprint()`。どちらかが `null` なら控えない（消去もしない。spec の (c)）。更新が失敗したときは既存の控えを消さない（(a)）。外部への要求（天気の取得）はロックの外。`runExclusively` が例外のときは控えない（T010）。コンストラクタに足す依存は、`CountClosedDays` のように省略可能な引数にして、既存の `tests/Unit/Application/UseCase/RefreshWeatherForecastTest.php` の呼び出しを壊さない。失敗はログ（クラスとコードだけ）に出し、戻り値は変えない。T010 を通す
- [X] T015 [US1] `CountClosedDays`（`src/Application/Outlook/CountClosedDays.php`）：`addDay` に `$recordAccuracy`（`AccuracySwitch::isEnabled()`）を渡す。`execute()` を、「有効（`OutlookSwitch` が on で、欠航の定義が空でない）なときだけ `count()` を実行（今の try）」→「**その後に、有効かどうかに関係なく**、過ぎた日の控え（`service_date < 今日`）の消去を、**別の try** で実行」の順に組み直す。消去が `count()` より先に動くと、昨日の控えが `addDay` に渡る前に消えて、当たり外れが 1 件も記録されない。**消す行があるときだけ書く**（T007 の確認を先に行う）。失敗はログ（クラスとコード）に出し、削除は止めない。T011 を通す
- [X] T016 [US1] `OutlookStatusCommand`（`src/Command/OutlookStatusCommand.php`）に、T012 の出力を足す。コンストラクタに `AccuracySwitch` を足す。T012 を通す
- [X] T017 [US1] `config/services.yaml` の配線（`RefreshWeatherForecast`・`CountClosedDays`・`OutlookStatusCommand`・`InfoController` への `AccuracySwitch` などの注入。`AccuracySwitch` のサービス定義は T006）。`app:check-deploy-config`（`CheckDeployConfigCommand`）：`OUTLOOK_ACCURACY_ENABLED` が `1` でも天気が無効、または `/outlook` を出す条件を満たさないときは、**無効として扱い（`AccuracySwitch` が false になるだけ）、起動は止めない**。`app:check-deploy-config` での知らせ方は、既存の `OUTLOOK_WEATHER_*` の検証の形に合わせる。テストする（`CheckDeployConfigCommandTest`）
- [X] T018 [US1] 運営者向けの文書 `docs/deploy.md`（`--weather-only` が段階の集計と控えも消すことを書く）：有効化の手順（検証記録に記録してから）、停止の手順（`OUTLOOK_ACCURACY_ENABLED` を空にして `dc up -d` → 実行中の weather-refresh が終わるのを待つ（`flock /tmp/tkn-weather.lock true`）→ `app:outlook:purge --weather-only` → **`backups/` に残った分を手で消す**）、`app:outlook:status` の見方（1 行が 1〜2 日分になりうるので、端末の外に出さない）、判断のしかた（spec の「判断のしかた」。判断は運営者が行う）、環境変数の表への `OUTLOOK_ACCURACY_ENABLED`（有効にする条件：`/outlook` を出す条件を満たし、天気の機能が有効であること）、`OUTLOOK_STAGE_LOW_RATE`・`OUTLOOK_STAGE_HIGH_RATE` を変えると当たり外れの集計が別の行に分かれること（FR-001）
- [X] T019 [US1] **（実装済み。文案は R8 の文案で、運営者承認済み 2026-12-18）** （FR-007）`/about`・`/sources` の告知：`templates/info/sources.html.twig`・`templates/info/about.html.twig`・`src/Presentation/Controller/InfoController.php`（`keepsDays()` と同じ形の判定を足し、テンプレートへ渡す。`hasAccuracyRecords()` が読めないときは、残っているものとみなす）。有効のとき、または行が残っているときに、[research.md](research.md) R8 の文案を出す（`InfoController::keepsDays()` と同じ形。`src/Presentation/Controller/InfoController.php`）。既存の「だけを保存します」「日付は保存せず」の文（`sources.html.twig`）と「便名や、特定の日・便の記録は保存しません」（`about.html.twig`）は、そのときに「次のものを除き」の形に改める。`daily_record` との 4 通りで出し分ける。**文案は運営者が承認した（2026-12-18）。** 画面の文言に社名を書かない（CLAUDE.md §6）。T013 を通す
- [X] T020 [US1] 関連 spec の記述の整合：001 FR-020〜022・002 FR-002・FR-003・FR-012・003 FR-008 は PR #118 で改訂済み。実装で食い違いが出たら、この PR で直す。`README` に機能の一文を足す必要があるかを確かめ、要るときだけ足す
- [X] T021 [US1] [quickstart.md](quickstart.md) の 1・2 を実行して結果を PR に書く（`php bin/phpunit tests/Unit tests/Integration tests/Functional`、PHPStan、CS Fixer、`composer lint`、手元の `app:outlook:status`・`app:outlook:purge --weather-only`）。本番の確認（quickstart の 3）は T022 の後

**PR 2 の確認**: 本番のフラグは空のまま。`/outlook` の表示は変わらない。`/about`・`/sources` の文言は、フラグが空のときは今のまま。

## Phase 4: 運営者の作業（コードの PR ではない）

- [X] T022 **有効にする（運営者の作業。2026-12-18 18:21 ごろ有効にした。検証記録 §10）**：Open 1〜5 は 2026-12-18 に決定済み（[research.md](research.md)）。残りは、`OUTLOOK_ACCURACY_ENABLED=1` を設定する日時を検証記録 §10 に記録し（最初の日ごとの目安が出る前まで）、有効にすること。手順は `docs/deploy.md`「天気を使った目安の当たり外れの記録」。本番の確認は quickstart の 3：有効化の直後に `Accuracy record: yes`、目安が出る前は `Stage notes waiting` が 0 のまま（正常）、翌日の段階が出ている日に限り、その後の取得で 1 以上、日付が変わった後の最初の数えで、その日の控えが消えて表に 1 日が増える

## 依存関係
- T001 は、T008 の設計（ロックの中で書く）の前提を確かめる。T014 の前に済ませる。
- T002・T004・T005・T006 は、互いに独立（`[P]`）。T003 は T004 と列を一致させるので、続けて行う。T007 は T005 に、T008・T009 は T003・T004・T007 に依存する。
- T010〜T013 は、T008 までが済んでから書く（`[P]`）。T014 は T010、T015 は T011、T016 は T012、T019 は T013 に対応する。
- Open 1 は決定済みなので、PR 2 に決定待ちの項目はない。T017 の他の配線、T018・T019・T020 は、T015・T016 の後で、T014 に依存しない。文案（Open 3）は 2026-12-18 に承認済み。
- PR 1（T001〜T009）を merge してから PR 2（T010〜T021）を始める。
- T022 は、PR 2 の merge と、Open の回答の後。

## 実装の戦略
- **最初の PR（基盤）**：何も呼ばれないので、本番に影響しない。マイグレーションだけが本番で走る（`docs/deploy.md` の手順。既存の 003・005 のマイグレーションと同じ）。
- **2 つ目の PR**：フラグが空のままなので、挙動は変わらない。ただし `CountClosedDays` の消去の SELECT が、sync（2 分ごと）と prune（10 分ごと）で 1 回ずつ増える（読み取りだけ）。
- 有効化は、最初の日ごとの目安が `/outlook` に出る前（2027 年 2 月ごろ。推定）まで。それ以前は、記録するものがない。
