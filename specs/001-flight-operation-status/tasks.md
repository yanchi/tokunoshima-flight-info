---
description: "当日の運航状況の表示（Phase 2）のタスク"
---

# Tasks: 当日の運航状況の表示（Phase 2）

**Input**: [spec.md](spec.md)、[plan.md](plan.md)、[research.md](research.md)、[data-model.md](data-model.md)、[contracts/](contracts/)、[quickstart.md](quickstart.md)

**Tests**: 含める（`CLAUDE.md` §9、§11）。テストを先に書く。テストは外部の API を呼ばない。架空のデータには「テスト専用」と明記する。

## 全体の約束
- 本番のフラグは無効のまま。どの PR をマージしても本番の画面は変わらない。
- 本番での有効化、cron の登録、`ODPT` の追加の呼び出しは、このタスクに含めない（Go 判定の後）。
- ログに、認証情報・便名・状態・時刻・自由記述を出さない。
- 1つのタスクを終えるごとに `vendor/bin/phpunit`、`vendor/bin/phpstan analyse`、`vendor/bin/php-cs-fixer fix --dry-run`、`composer lint` を通す。

## PR の区切り
| PR | タスク | plan.md の段 |
| --- | --- | --- |
| 1 | T001〜T016 | 1（取得・保存・削除・フラグ） |
| 2 | T017〜T029 | 2（盤面の表示。欠航日の確認ができる） |
| 3 | T030〜T041 | 3（開いた画面の期限切れ、監視、purge、運用） |
| — | T042〜T046 | 公開の前の確認（運営者） |

## Phase 1: Setup

- [X] T001 `.env`、`.env.test`、`config/services.yaml` に `OPERATION_STATUS_ENABLED`（空。`1` のときだけ有効）、`OPERATION_MAX_AGE_SECONDS`（420）、`OPERATION_FUTURE_TOLERANCE_SECONDS`（60）、`OPERATION_DATABASE_URL`（`var/operation/operation_%kernel.environment%.db`）を追加する。数値は `env(int:)` を使わず文字列で受けて検証する（時刻表の閾値と同じ方針）
- [X] T002 [P] `config/packages/doctrine.yaml` に運航情報用の DBAL 接続 `operation` を追加する。ORM は割り当てない。この接続は SQL とパラメータをログに出さない。`default` 接続と Migrations は変えない
- [X] T003 [P] `config/packages/monolog.yaml` に専用チャンネル `operation_sync` を追加し、`timetable_sync` と同じく本番で全件出す
- [X] T004 [P] `mbstring` が本番イメージ（`docker/production/Dockerfile`）で使えるかを確かめ、結果を `specs/001-flight-operation-status/research.md` の R6 に書く。使えなければ追加する

## Phase 2: Foundational（取得と保存。すべての画面の前提）

### テスト
- [X] T005 [P] `tests/Unit/Domain/Flight/OperationFreshnessPolicyTest.php`：期限 ＝ min(`validUntil`、`generatedAt` ＋上限)。期限ちょうど、上限が先、未来の許容の内と外、設定値が不正なら表示しない
- [X] T006 [P] `tests/Unit/Infrastructure/Provider/Odpt/OdptOperationMapperTest.php` と `tests/Support/FictionalOdptOperation.php`：便名が複数、状態キーなし、未知の状態値、任意項目の欠落、`dc:date` / `dct:valid` の欠落、TKN 側の空港が違う、`HH:MM` の形式違い、`dc:date` の日付（JST）が取得日と違う、1件の失敗で全体が失敗、失敗の理由に値が含まれない
- [X] T007 [P] `tests/Integration/Infrastructure/Provider/Odpt/OdptOperationClientTest.php`：MockHttpClient で URL とパラメータ名の固定、キーが空なら要求しない、429・5xx は2回まで再試行、全試行の上限60秒、例外のメッセージに URL とキーが出ない
- [X] T008 [P] `tests/Integration/Infrastructure/Persistence/Operation/SqliteOperationStoreTest.php`：方向ごとの置き換え、古い取得では置き換えない、今日でない serviceDate は読めない、prune で消える、消した内容がファイルのバイトに残らない、表がなくても読み出しは安全

### 実装
- [X] T009 [P] `src/Domain/Flight/OperationStatus.php`（spec.md の対応表の提供元の値に1対1。表にない値は `Unrecognised`。状態キーなしは null）と `src/Domain/Flight/OperationFreshnessPolicy.php`
- [X] T010 [P] `src/Application/DTO/FlightOperation.php`、`OperationSnapshot.php`、`OperationAttempt.php` と、`src/Application/Port/OperationProviderInterface.php`、`OperationStoreInterface.php`、`OperationLockInterface.php`、`OperationFetchFailed.php`。制約は data-model.md のとおり：flightNumbers は「1件以上、`FlightNumber` の形式」、origin / destination は「TKN 側は○、相手側は任意」「TKN 側が `TKN` でなければ失敗」、generatedAt は必須で「取得日（JST）と同じ日。許容を超える未来でない」、validUntil は必須、scheduledTime / estimatedTime は `HH:MM`。実績時刻と運航会社は持たない
- [X] T011 `src/Infrastructure/Provider/Odpt/OdptOperationClient.php`、`OdptOperationMapper.php`、`OdptOperationProvider.php`（エンドポイントは検証記録 §3。`odpt:operator=odpt.Operator:JAL` と TKN の空港パラメータ。HttpClient は URL をログに出さない `odpt.http_client`。再試行は `BoundedRetryStrategy`、2回、全体60秒。取得時刻は最初の要求の前に取る）。test 環境のキーは空にする（`config/services.yaml` の `when@test`）
- [X] T012 `src/Infrastructure/Persistence/Operation/SqliteOperationStore.php`：接続 `operation`。表がなければ作る。`PRAGMA secure_delete = ON`。方向ごとの置き換えは1トランザクション。直近の `OperationAttempt` も方向ごとに1件持つ。履歴は持たない。DB ファイルのディレクトリ（`var/operation/`）がなければ作る。例外はクラス名とエラーコードだけをログに残す
- [X] T013 `src/Application/UseCase/RefreshFlightOperations.php` と `PruneFlightOperations.php`、`src/Infrastructure/Lock/SymfonyOperationLock.php`（時刻表とは別のロック名）。順序：無効なら何もしない → 前日以前を削除 → 方向ごとに取得・置き換え。空の応答と検証の失敗では保存を変えない。`PruneFlightOperations` も同じロックを取る
- [X] T014 `tests/Unit/Application/UseCase/RefreshFlightOperationsTest.php` と `PruneFlightOperationsTest.php`：無効なら要求しない、取得が失敗しても削除する、片方向の失敗が他方に影響しない、空の応答は `empty` として記録、ログに便の中身が出ない。便名や自由記述を含むメッセージの例外を投げ、ログに残らないことも確かめる
- [X] T015 `src/Command/SyncOperationCommand.php`（`app:operation:sync`。保存できない方向があれば終了コード1、無効は0）と `PruneOperationCommand.php`（`app:operation:prune`。無効でも消す）、`tests/Integration/Command/OperationCommandsTest.php`
- [X] T016 既定が無効で画面が変わらないことを `tests/Functional/OperationDisabledTest.php` で確かめる（保存があっても `/` と `/flights` に運航状況が出ない）

**Checkpoint**: 手元で `OPERATION_STATUS_ENABLED=1` にすると、当日分を取得して保存・削除できる（PR 1）

## Phase 3: User Story 1 - 今日の便が飛ぶかを確かめる（P1）🎯

**Goal**: 当日の盤面に、状況・見込み時刻・生成時刻を表示する。

**Independent Test**: 架空の運航情報を保存し、`/` に状況と時刻が出る。有効期限内のものだけが出る（期限の判定はこの段で入れる）。

### テスト
- [X] T017 [P] [US1] `tests/Unit/Application/UseCase/GetDailyFlightsOperationTest.php`：便名の一致（複数便名）と区間で1対1だけ結び付ける、時刻は使わない、複数の当たり・区間違い・相手側の空港なしは結び付けず行は「運航状況未確認」、備考のある便にも結び付く、運航情報だけの便は別枠、翌日以降には出さない、期限切れ・前日の serviceDate は出さない。方向の期限は便の中で最も早いもの
- [X] T018 [P] [US1] `tests/Unit/Presentation/Twig/OperationLabelTest.php`：spec.md の対応表の全行を、出発と到着の両方で確かめる（到着の「出発地で〜」、`Estimated*` は「出発前」「到着前」、`Other` は「その他」、未知は「状況不明」、状態なしは「運航状況未確認」）
- [X] T019 [P] [US1] `tests/Unit/Application/Operation/FreeTextPolicyTest.php`：概要か理由に「日本航空」「日本エアコミューター」「JAL」「JAC」（全角・小文字を含む）があれば全部出さない、前後に英字がある語は当たりにしない、`JL` の便名は当たりにしない、`ja` がなければ出さない
- [X] T020 [P] [US1] `tests/Functional/BoardOperationTest.php`：spec.md の User Story 1 の受け入れシナリオ 1〜7。社名を含まない画面であること、HTML の中身は自由記述をエスケープすること。運航情報の取得日時と取得元が、時刻表の「最終取得」「取得元」とは別の行に出ること（時刻表が未取得の場合も）

### 実装
- [X] T021 [P] [US1] `src/Application/Operation/FreeTextPolicy.php`（research.md R6）。出さない場合の文言は「提供元の説明は表示していません。ご利用の航空会社の公式サイトでご確認ください。」。出さなかった件数だけを `OperationAttempt.omittedFreeText` に記録するよう `RefreshFlightOperations` を直す
- [X] T022 [P] [US1] `src/Presentation/Twig/FlightBoardExtension.php` に、`OperationStatus` と発着方向から文言を返す関数を追加する。今の `FlightStatus` の関数は変えない
- [X] T023 [US1] `src/Application/DTO/` の `FlightRow`、`NotedFlightRow`、`DailyFlightBoard` に運航情報（行ごと、運航情報だけの便、方向の表示状態 `disabled|available|none|expired`、生成時刻、有効期限）を持たせる。時刻表が表示できない状態でも運航情報だけの便を持てるよう、`DailyFlightBoard` の不変条件を直す
- [X] T024 [US1] `src/Application/UseCase/GetDailyFlights.php`：当日だけ運航情報を読み、data-model.md「結び付け」のとおりに結び付ける。運航情報の読み出しの失敗は時刻表の表示に影響させず、`none` と同じにして例外のクラス名とエラーコードだけを記録する（テストで確かめる）
- [X] T025 [US1] `templates/board/_board.html.twig` と `public/styles/app.css`：contracts/ui.md の配置（列を増やさない。状況の欄に「運航情報の予定 HH:MM」「見込み HH:MM」、自由記述は行の下）、「運航情報の生成時刻」「運航情報の有効期限」「運航情報の取得日時」「運航情報の取得元」（公共交通オープンデータセンター）、「時刻表の便と結び付けていない運航情報」の枠、時刻表が出せないときの「本日の運航情報」（説明「時刻表は表示できません。以下は、時刻表と照合していない運航情報です。」）、`data-operation-value` と `data-operation-expires-in`

**Checkpoint**: 手元で実データを表示できる

## Phase 4: User Story 2 - 情報が古いときに、古いと分かる（P1）

**Goal**: 使える情報がないとき・期限が切れたときに、そうと分かる。

**Independent Test**: 取得失敗と期限切れを起こし、状況と時刻が消えて案内に置き換わる。US1 と同じ PR（2）で出す。

- [X] T026 [P] [US2] `tests/Functional/BoardOperationStaleTest.php`：spec.md の User Story 2 の受け入れシナリオ 1、2、4〜7（開いた画面の 3 は T030）。「方向ごとの状態と表示」の全行
- [X] T027 [US2] `templates/board/_board.html.twig`：`none` は「運航情報を取得できません」、`expired` は「最終取得から時間が経過しています」の見出し。本文はどちらも「運航状況（遅延・欠航など）を表示できません。」＋「更新停止／要公式確認」で、公式運航情報の案内文を続ける
- [X] T028 [US2] `templates/board/_board.html.twig`、`templates/info/about.html.twig`、`templates/info/sources.html.twig`：有効なときだけ、contracts/ui.md の承認済みの文言に差し替える（無効なら今のまま。FR-011）。`/about` の「時刻表しかない便は…」は残す
- [X] T029 [US2] 運航状況を含みうる応答（有効なときの `/` と `/flights` の当日）に `Cache-Control: no-store` を付ける（`src/Presentation/Controller/BoardController.php`）。`tests/Functional/BoardOperationStaleTest.php` で確かめる

**Checkpoint**: quickstart.md の手順で欠航日の確認ができる（PR 2）

- [X] T030 [US2] `public/scripts/operation-expiry.js` を作り、`templates/base.html.twig` から必要な画面だけ読み込む：`data-operation-expires-in` の経過で `data-operation-value` を隠し、行の状況を「運航状況未確認」にして「情報が古くなりました。再読み込みしてください」と再読み込みのリンクを出す。`visibilitychange` と `pageshow` でも経過時間を確かめる。データの取得はしない。時刻表が表示できない画面では「本日の運航情報」の見出しと説明も隠し、期限切れの表示にする
- [x] T031 [US2] `tests/Functional/BoardOperationStaleTest.php` に、目印の属性と秒数、無効なときにスクリプトを読み込まないことを追加する。スマートフォンでの動き（画面を消して戻る、「戻る」操作）は quickstart.md のとおり手で確かめ、結果を PR に書く（テストは追加済み。スマートフォンでの手の確認は 2026-12-09 に運営者が本番で行い、開いたまま放置・画面を消して戻る・「戻る」操作の3種と到着タブで、期限後に「情報が古くなりました」の枠が出て、時刻表の行が「運航状況未確認」に戻ることを確かめた。端末とブラウザの名前は記録していない）

## Phase 5: User Story 3 - 運営者が、公開を管理し、条件を守る（P2）

**Goal**: 監視、削除、停止ができる。

**Independent Test**: 無効なら画面が変わらない、日付が変わった後に前日分が残らない、取得の異常が `/health/operation` で分かる。

- [X] T032 [P] [US3] `tests/Functional/HealthTest.php` に `operation`（`disabled|ok|stale`、方向ごとの `status` と `fetchAgeSeconds`）を追加する。無効なら今の全体の結果と HTTP を変えない。`stale` は 503。便の中身を出さない
- [X] T033 [US3] `src/Application/UseCase/CheckOperationHealth.php` を作り、`src/Presentation/Controller/HealthController.php` に追加する
- [X] T034 [P] [US3] `src/Application/UseCase/PurgeTimetableData.php` と `src/Command/PurgeTimetableDataCommand.php`：運航情報もすべて消す（FR-022）。時刻表と運航情報のロックを両方取る。片方の失敗を成功と報告しない。`tests/Integration/Command/PurgeTimetableDataCommandTest.php` を直す
- [X] T035 [P] [US3] `src/Command/CheckDeployConfigCommand.php`：有効なときに、数値の設定が不正、`ODPT_CONSUMER_KEY` が空、`OPERATION_DATABASE_URL` が時刻表の DB と同じファイル、のいずれかなら失敗する。テストを追加する
- [X] T036 [US3] `compose.prod.yml`（環境変数4つ。`OPERATION_STATUS_ENABLED` は既定で空、`var/operation` は tmpfs）と `docker/production/entrypoint.sh`（`var/operation` を作り、www-data の所有にする。root で作られたディレクトリは www-data が読めない）
- [X] T037 [US3] `scripts/verify-prod.sh`：本番相当で、既定が無効、`var/operation` が tmpfs、DB ファイルがバックアップの対象（`tkn.db`）と別、www-data が書ける、を確かめる

## Phase 6: Polish & Cross-Cutting

- [X] T038 [P] `docs/deploy.md`：環境変数、cron（`app:operation:sync` 2分ごと、`app:operation:prune` 10分ごと、`flock -n` は2つのコマンドの両方に、時刻表と別のファイルで付ける。`-u www-data` で実行する。**Go 判定の後に登録**）、デプロイで両方の cron を止めて戻す、停止の手順（設定を消してコンテナを作り直す。停止の後も `app:operation:prune` の cron は残す）、`/health` の読み方
- [X] T039 [P] `docs/data-source-verification.md`：§2「許諾終了時の削除」に運航情報を加える（cron、purge、tmpfs）。§8 の未決（同期間隔、鮮度、失敗時の表示、状態の対応）を spec.md への参照で更新する。§10 の「運航状況の自動公開に必要なもの」を FR-027 に合わせる。判定は No-Go のまま
- [X] T040 [P] `README.md` に、手元で運航状況を確かめる方法と、翌日の削除を書く
- [x] T041 quickstart.md の自動テストと手順を通し、食い違いがあれば quickstart.md を直す（2026-12-09 に通した。自動テスト・PHPStan・CS・lint は通過。実データは手元で `app:operation:sync` と `php -S` を実行し、`/` と到着の一覧に取得時刻・有効期限の目印・期限切れ用スクリプト・「運航状況未確認」の行が出て、`Cache-Control: no-store` であること、`/health/operation` が ok であることを確かめた。スマートフォンの確認は T031。食い違いは、環境変数でフラグを渡すと `php -S` が読まない点で、quickstart.md に注意を足した。手元の運航情報DBは確認後に消した）

### 公開の前の確認（運営者。コードのタスクではなく、PR の完了の条件にしない）
- [x] T042 欠航が出た日に、手元で当日中に確認し、要点を `docs/data-source-verification.md` に書く（FR-027、U-1。2026-12-01 の決定で公開後に行う。手順は `docs/deploy.md`「欠航が出た日の確認」。欠航を知る仕組みは、2026-12-09 に ODPT の状態値でのメール通知（FR-028）に改めた。2026-12-16 に欠航の日の確認を終えた。`docs/data-source-verification.md` §6「欠航の観測と当日の画面の確認（2026-12-16。T042）」）
- [x] T043 夕方以降・深夜0時前後・`dct:valid` の実際の更新間隔を観測し、`docs/data-source-verification.md` に書く（U-4〜U-6）
- [x] T044 実データの 1 時点（SC-005）で画面と提供元を突き合わせ、`docs/data-source-verification.md` に書く（SC-005）
- [x] T045 当日を過ぎた情報が残る場所（VPS のスナップショット、スワップ、ログ、端末のバックアップ）を確かめて `docs/data-source-verification.md` に書く（U-11）
- [x] T046 未決事項ごとの扱いと Go / No-Go を `docs/data-source-verification.md` §10 に記録する（2026-12-02 に記録。Go（条件付き）。同日 11:31 に本番で有効化した）

### 監視の分離（2026-12-01 追加）
- [X] T047 運航情報の監視を `/health/operation` と `operation-monitor.yml` に分ける（FR-027。contracts/operations.md）。T032・T033 の `/health` の `operation` は、これで置き換えた

## Dependencies & Execution Order

- Phase 1 → Phase 2 → US1 と US2（T026〜T029 は T023〜T025 の後） → T030・T031 → US3 → Polish
- `_board.html.twig` を触る T025、T027、T028 は順番に行う
- US3 の T032〜T035 は Phase 2 の後なら US1 と独立。ただし PR は 3 にまとめる
- T042 は PR 2 の後ならいつでも。欠航はいつ出るか分からないので、PR 2 を優先する

## Parallel の例

- Phase 2 のテスト T005〜T008、実装の T009・T010
- US1 のテスト T017〜T020、実装の T021・T022
- US3 の T032、T034、T035

## Implementation Strategy

- **最初の区切り（MVP）**: PR 1 ＋ PR 2。欠航日の確認ができる状態になる。US1 は US2 の期限切れの扱いなしでは公開しない
- 本番に出すのは PR 3 の後で、T042〜T046 と Go 判定が済んでから
