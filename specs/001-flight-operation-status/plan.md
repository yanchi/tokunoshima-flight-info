# Implementation Plan: 当日の運航状況の表示（Phase 2）

**Branch**: `001-flight-operation-status` | **Date**: 2026-11-30 | **Spec**: [spec.md](spec.md)

**Input**: Feature specification from `/specs/001-flight-operation-status/spec.md`

## Summary

ODPT の当日の出発・到着情報を2分ごとに取得し、時刻表とは別の SQLite ファイル（本番はメモリ上）に当日分だけ置き、有効期限内のものを時刻表の行に結び付けて表示する。取得と表示は設定で既定無効。判断の理由は [research.md](research.md)。

## Technical Context

**Language/Version**: PHP 8.4（本番イメージは 8.4.27）

**Primary Dependencies**: Symfony 7.4（HttpClient、Console、Lock、Monolog、Twig）、Doctrine DBAL。依存の追加はしない

**Storage**: 時刻表は今の SQLite のまま。運航情報は別の SQLite ファイル（DBAL の第2接続。ORM・Migrations は使わない）

**Testing**: PHPUnit（Unit / Integration / Functional、MockHttpClient、MockClock）、PHPStan、PHP-CS-Fixer

**Target Platform**: 共用 VPS の1コンテナ（nginx + php-fpm）。定期実行は VPS の cron から `docker compose exec`

**Project Type**: Web アプリ（サーバー描画）

**Performance Goals**: 取得は2分ごと、2方向で1日1440回（再試行を最大（2回）まで行っても4320回。実測の上限は1日24000回、1分60回）

**Constraints**: 有効期限は短い（取得後およそ3分40秒〜6分47秒。2026-11-19 の1日分）。当日分だけ保存。第三者が再利用できる形で出さない。ログに便の中身を残さない

**Scale/Scope**: 1日あたり出発7・到着7便程度（観測値）。画面は `/` と `/flights`（当日）

## Constitution Check

`.specify/memory/constitution.md` はひな形のままなので、`CLAUDE.md` を基準にする。

| 原則 | 判定 | 備考 |
| --- | --- | --- |
| 正確性と利用許諾の優先（§2） | 適合 | 既定無効、期限切れは非表示、推測で状況を作らない |
| 依存の向き（§4） | 適合 | ODPT の項目名は Infrastructure 内に閉じる |
| Controller から HttpClient や Doctrine を呼ばない（§4） | 適合 | UseCase を経由 |
| cron + Console、常駐ワーカーなし（§3） | 適合 | |
| 同期・障害時の挙動（§8） | 適合 | 検証失敗は保存しない、トランザクション、タイムアウト、バックオフ |
| データモデル案（§5） | 差異あり | 下の Complexity Tracking |
| Doctrine ORM + Migrations（§3） | 差異あり | 同上 |
| 自動公開のゲート（§7） | 適合 | Go 判定（2026-12-02）の後、同日に本番で有効にした |

設計（Phase 1）の後に見直し、判定は変わらない。

## Project Structure

### Documentation (this feature)

```text
specs/001-flight-operation-status/
├── spec.md
├── plan.md
├── research.md
├── data-model.md
├── quickstart.md
├── contracts/
│   ├── ui.md
│   └── operations.md
└── checklists/requirements.md
```

### Source Code (repository root)

```text
src/
├── Domain/Flight/            OperationStatus, OperationFreshnessPolicy
├── Application/
│   ├── Port/                 OperationProviderInterface, OperationStoreInterface, OperationLockInterface
│   ├── DTO/                  FlightOperation, OperationSnapshot, 盤面の行の拡張
│   └── UseCase/              RefreshFlightOperations, PruneFlightOperations,
│                             GetDailyFlights（結び付けを追加）, CheckOperationHealth
├── Infrastructure/
│   ├── Provider/Odpt/        OdptOperationClient, OdptOperationMapper, OdptOperationProvider
│   └── Persistence/Operation/ SqliteOperationStore
├── Presentation/             表示ラベル、Cache-Control、/health/operation
└── Command/                  app:operation:sync, app:operation:prune
templates/board/              状況の欄、運航情報だけの一覧
public/scripts/               operation-expiry.js
config/、compose.prod.yml、docker/production/entrypoint.sh
tests/{Unit,Integration,Functional}/、tests/Support/（テスト専用の架空データ）
```

**Structure Decision**: 今の構成に追加する。時刻表の同期・ゲートの処理は変えない。変える既存の処理は、盤面の組み立て、`/health`、`app:timetable:purge`、デプロイ前チェック。

## 実装の順番

| 段 | 内容 | できるようになること |
| --- | --- | --- |
| 1 | 取得・検証・保存・削除、設定のフラグ、コマンド | 手元で当日分を取得して保存できる |
| 2 | 盤面の表示（結び付け、状態の対応、自由記述、期限切れ） | 手元で画面を確認できる。**欠航日の確認（FR-027）はここから可能** |
| 3 | 開いたままの画面の期限切れ、`/health`、purge、デプロイ前チェック、cron と運用の手順 | Go 判定の確認項目がそろう |

各段を1つの PR にする。どの段をマージしても、本番はフラグが無効なので画面は変わらない。

## Complexity Tracking

| Violation | Why Needed | Simpler Alternative Rejected Because |
|-----------|------------|-------------------------------------|
| 運航情報に Doctrine ORM / Migrations を使わず、DBAL の第2接続にする | 別の DB ファイルにする決定（FR-020）。当日で消えるので、版管理するスキーマが要らない | ORM の第2 EntityManager は、設定とマイグレーションの系統が増える |
| `CLAUDE.md` §5 の初期案の `FlightOperation.status`（7値）を使わず、提供元の値ごとの状態を持つ（§5 は 2026-11-30 に改めた） | 値をまとめると意味が変わる（承認済みの対応表） | 7値では「天候調査中」などを表せない |
| `schedule_id` で時刻表に関連付けて保存しない | 結び付けは表示のたびに行う。時刻表の取り替えの影響を受けない | 保存時に結び付けると、時刻表の更新で食い違う |
