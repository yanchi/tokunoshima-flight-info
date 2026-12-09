# Quickstart: 動作の確認

## 準備
- `composer install`。テストは外部の API を呼ばない。
- 手元で実データを見る場合だけ、`.env.local` に `ODPT_CONSUMER_KEY` と `OPERATION_STATUS_ENABLED=1`。本番には設定しない。

## 自動テスト
```bash
vendor/bin/phpunit && vendor/bin/phpstan analyse && vendor/bin/php-cs-fixer fix --dry-run && composer lint
```
受け入れシナリオ（spec.md の User Story 1〜3）を、架空データの Functional テストで確かめる。特に：無効なら画面が変わらない、期限切れ、0時またぎ、空の応答、社名を含む自由記述、結び付けられない便。

## 手元で実データを確認（欠航日など）
```bash
php bin/console app:operation:sync && php -S 127.0.0.1:8000 -t public
```
- `/` を開き、提供元の内容と画面を突き合わせる（SC-005）。2分ごとに同期を実行する。
- `.env.local` に `OPERATION_STATUS_ENABLED=1` を書いていないと、`app:operation:sync` は何も取得せずに成功で終わる。
- フラグを環境変数で渡す場合、`php -S` は `-d variables_order=EGPCS` を付けないと環境変数を読まず、画面と `/health/operation` が「無効」のままになる（`app:operation:sync` は環境変数を読むので取得できる）。`.env.local` に書けば、この指定はいらない。
- 記録するのは、状態値、項目の有無、件数などの要点だけ。
- **翌日に `php bin/console app:operation:prune` を実行し、生データを保存していれば削除する。** 開発用のログと端末のバックアップに残らないことは、2026-12-02 に確かめた（U-11。手元の端末は Time Machine なし・FileVault 有効。2026-12-09 に、ほかのバックアップ・同期の仕組みが動いていないことも確かめた。検証記録 §10）。

## 画面の期限切れ
スマートフォンで開いたまま期限を過ぎる、画面を消して戻る、「戻る」操作で、状況が隠れることを確かめる。手元のサーバーをスマートフォンから開くには、`php -S 0.0.0.0:8000 -t public` にして、同じネットワークから端末の IP で開く（信頼できるネットワークでだけ行い、確認が済んだら止める。取得した情報を他人に見せない）。隠れた後は、「情報が古くなりました。再読み込みしてください」が出て、時刻表の行が「運航状況未確認」になる。
