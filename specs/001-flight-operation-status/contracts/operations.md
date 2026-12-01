# 運用の Contract

## 設定
| 環境変数 | 既定 | 内容 |
| --- | --- | --- |
| `OPERATION_STATUS_ENABLED` | 空（無効） | `1` のときだけ取得と表示を行う |
| `OPERATION_MAX_AGE_SECONDS` | 420 | `dc:date` からの上限 |
| `OPERATION_FUTURE_TOLERANCE_SECONDS` | 60 | 未来の時刻の許容 |
| `OPERATION_DATABASE_URL` | `var/operation/` の下 | 時刻表とは別のファイル |

有効なときに値が不正なら、`app:check-deploy-config` が失敗する。画面は表示しない側に倒す。

## コマンド
| コマンド | 動き | 終了コード |
| --- | --- | --- |
| `app:operation:sync` | 前日以前を消し、2方向を取得して置き換える。無効なら何も取得しない。鮮度の設定が不正なら、削除だけして取得せず、両方向に失敗を記録する | 保存できない方向があれば 1。無効は 0 |
| `app:operation:prune` | 今日（JST）でない分を消す。無効でも消す。同期と同じ運航情報のロックを取る | 失敗は 1 |
| `app:timetable:purge --confirm` | 運航情報も消す | 今のまま |

## cron（本番。Go 判定の後に登録）
- `app:operation:sync`：2分ごと、`flock -n`（時刻表とは別のファイル）
- `app:operation:prune`：10分ごと、`flock -n`（同期とは別のファイル）（取得が止まっても、SC-006 の1時間以内に消す）
- デプロイの手順で、両方を止めて戻す
- 公開を停止した後も、`app:operation:prune` は残す

## `/health/operation`
時刻表の `/health` と分け、アドレスと HTTP ステータスを別にする（FR-026・FR-027。2026-12-01 運営者決定）。応答は `{"status": "disabled|ok|stale", "departure": {"status", "fetchAgeSeconds"}, "arrival": {...}}`。有効なときに、どちらかの方向に期限内の情報がなければ `stale` とし、HTTP 503。無効なら `{"status": "disabled"}` だけを返し、HTTP 200。`/health` は時刻表だけを返し、運航情報を含めない。便の中身は出さない。

外からの監視は `.github/workflows/operation-monitor.yml`（時刻表の `monitor.yml` とは別）。実行は日本時間 07:17〜20:17 の毎時に限り、時間帯の外は確かめない（2026-12-01 運営者決定）。

## ログ
専用のチャンネル。方向、結果、件数、失敗の理由（位置と項目名）、呼び出しの残り回数だけ。認証情報、便名、状態、時刻、自由記述は出さない。
