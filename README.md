# 徳之島 フライト運航情報システム

徳之島空港（TKN / RJKN）発着便の運航情報（定刻・遅延・欠航など）を確認するためのシステム。

このリポジトリのシステムと文書は、公共交通オープンデータセンターにおいて提供されるデータを利用している。

## 動作環境

- PHP 8.4 以上（拡張：ctype, iconv。`composer.json` の `require` と揃える）
- Composer 2
- Symfony 7.4 LTS

## セットアップ

```sh
composer install
php bin/console doctrine:migrations:migrate   # DB（SQLite）のテーブルを作る・更新する
```

デプロイの手順は `docs/deploy.md`。本番イメージは起動時に `bin/release`（デプロイ前チェック・`doctrine:migrations:migrate`・キャッシュの作り直し）を実行し、失敗したら起動しない。`scripts/verify-prod.sh` で、本番と同じ構成をローカルで確かめられる（Docker が要る）。テーブルがないと、`/` は「運航情報を取得できません」の表示になる（エラーはログに残る）。SQLite は、`DATABASE_URL` のパスにファイルがないと空のファイルを作るので、パスを誤っても気づきにくい。永続化するボリュームのパスと合っているかを確かめる。

時刻表の公開について（`docs/data-source-verification.md` §7 手順 7・§8）：

- 画面は、DB にある最新のゲートの版の照合済みの期間を、そのまま公開する（`TIMETABLE_AUTO_PUBLISH=1` のときは、照合せずに保存した時刻表を公開する。`docs/data-source-verification.md` §7 手順 7「照合なしの自動公開」）。§7 手順 6 の判定が Go でない期間は、本番で `app:timetable:gate set` を実行しない
- デプロイの前に、本番の `timetable_gate_version` が空か、Go の後に設定した版だけであることを確かめる

ODPT のアクセストークンなどの認証情報は、開発では `.env.local` に書く（Git にコミットしない）。本番は実環境変数だけで渡す（`docs/deploy.md`）。`.env` にはコミットしてよい既定値だけを置く。

| 環境変数 | 内容 |
| --- | --- |
| `APP_SECRET` | Symfony のシークレット。値は Git にコミットしない。本番では実環境変数だけで渡す（`docs/deploy.md`） |
| `ODPT_CONSUMER_KEY` | ODPT のアクセストークン（開発は `.env.local` のみ。本番は実環境変数） |
| `DATABASE_URL` | DB の接続先。既定は環境ごとの SQLite ファイル（`var/data_<環境>.db`）。本番ではファイルを永続化するボリュームに置く（`docs/deploy.md`。本番では必ず設定する） |
| `CONTACT_RECIPIENT` | 問い合わせフォーム（`/contact`）の受信先メールアドレス（運営者）。どの画面にも出さない。空の間、`/contact` は 503「準備中」を返す。空でよいのは開発・テスト環境だけ |
| `CONTACT_FROM` | 問い合わせメールの差出人アドレス。さくらのレンタルサーバーでは、SMTP 認証のアドレスと同じにする（未確認）。どの画面にも出さない |
| `MAILER_DSN` | メール送信の接続先（例：`smtp://ユーザー名:パスワード@ホスト:587`。`@` は `%40`、パスワードの記号は URL エンコード）。パスワードを含むので `.env.local` か本番の実環境変数にだけ置き、Git にコミットしない。既定の `null://null` は何も送らない。本番では `null://` と `native://` をデプロイ前チェックで拒み、`/contact` も 503 にする |

### 運航状況（当日の遅れ・欠航など）を手元で確かめる

本番では 2026-12-02 から有効（`docs/data-source-verification.md` §10 の判定は Go（条件付き））。手元では、`.env.local` に `ODPT_CONSUMER_KEY` と `OPERATION_STATUS_ENABLED=1` を書くと、当日分を取得して表示できる。

```sh
php bin/console app:operation:sync    # 当日の出発・到着情報を取得して保存する（有効期限は数分なので、見る間は約2分ごとに実行する）
php -S 127.0.0.1:8000 -t public
php bin/console app:operation:prune   # 翌日に実行して、前日分を消す
```

保存先は `var/operation/`（時刻表の DB とは別のファイル）。取得した内容はコミットしない。生の応答を別に保存した場合も、翌日に削除する。仕様は `specs/001-flight-operation-status/`。

### 欠航のしやすさ（過去の集計）を手元で確かめる

既定は無効。`.env.local` に `OUTLOOK_ENABLED=1` と `OUTLOOK_CANCELLED_STATUSES=cancelled`（欠航と数える状態の値。テスト用の例で、本番には、欠航の状態値を観測して記録した後（`specs/002-cancellation-outlook/tasks.md` T034）にだけ設定する）を書くと、`app:operation:prune` が、過ぎた日の運航情報（`var/operation/`）を消す直前に、方向ごとの予定便数と欠航便数だけを月ごとに数える。

```sh
php bin/console app:operation:prune   # 過ぎた日を数えてから、運航情報を消す
php bin/console app:outlook:status    # 数えた日・月ごとの便数（便名や日ごとの結果は出ない）
php -S 127.0.0.1:8000 -t public       # /outlook に表示される（終わった月だけ）
php bin/console app:outlook:purge     # 保存した集計を全部消す
```

天気を使う目安（`specs/003-weather-outlook/`）は、`OUTLOOK_WEATHER_ENABLED=1` で有効になる。**既定は無効**で、境目の承認と、集計が止まったときの扱い（002 の U-I）の決定が済むまで有効にしない（`specs/003-weather-outlook/tasks.md` T009）。天気は Open-Meteo の公開 API から取る（キー不要）。自動テストは、外へアクセスしない（`StubWeatherProvider`）。

手元には過ぎた日の運航情報がないので、自動テスト（`php bin/phpunit`）の架空のスナップショットで確かめる。仕様は `specs/002-cancellation-outlook/`（手順は `quickstart.md`）。許諾は未確認（検証記録 §11.6）。

## 開発コマンド

```sh
php bin/phpunit                          # テスト
scripts/test.sh                          # 本番イメージと同じ PHP で、Docker の中でテスト（引数は PHPUnit に渡る）
vendor/bin/phpstan analyse               # 静的解析
vendor/bin/php-cs-fixer fix --dry-run --diff   # コーディング規約チェック
composer lint                            # YAML設定・Twig・サービスコンテナの検証
symfony server:start                     # 開発用サーバー（Symfony CLI）
APP_ENV=prod php bin/console app:check-deploy-config  # 本番デプロイ前チェック（APP_SECRET・CONTACT_RECIPIENT・CONTACT_FROM・MAILER_DSN が空、または MAILER_DSN が何も送らない設定（`null://` `native://`）なら失敗。prod 以外では常に失敗。本番のリリースでは `bin/release` が実行する）
```

手元の PHP 8.4.3 は、HTML パーサーが 4096 バイトの境目をまたぐ日本語を壊すため、画面のテストが落ちることがある（8.4.27 では再現しない）。`scripts/test.sh` を使うか、PHP を新しい版にする。

## ディレクトリ構成

- `src/Domain/`   — ドメイン層（便名・空港コード・運航状況・運航日・発着方向・鮮度判定）
- `src/Application/` — ユースケース（`GetDailyFlights`、`SyncTimetable`、`SetTimetableGate` など）、表示用DTO、照合のゲート（`Gate/`）、ポート（`TimetableProviderInterface`、`TimetableRepositoryInterface`、`TimetableGateRepositoryInterface` など）
- `src/Infrastructure/` — ポートの実装。ODPT の時刻表の取得（`Provider/Odpt/`）と、時刻表・ゲートの保存（`Persistence/Doctrine/`）。画面は、保存した時刻表をゲートの公開範囲と鮮度の判定に従って表示する（`docs/data-source-verification.md` §7 手順 7・§8）
- `src/Presentation/Controller/` — 画面（`/` 本日の発着一覧）
- `src/Presentation/Twig/` — 表示ルール（運航状況ラベル）
- `config/`       — Symfony の設定
- `migrations/`   — Doctrine のマイグレーション
- `templates/`    — Twig テンプレート
- `tests/Unit/`   — ユニットテスト
- `tests/Functional/` — 画面の機能テスト
- `tests/Support/` — テスト専用の架空データ・リポジトリ（本番では使わない）
- `docs/`         — 設計メモ・データソース検証記録

アーキテクチャと開発方針は `CLAUDE.md` を参照。
