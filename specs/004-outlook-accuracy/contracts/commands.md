# Contracts: コマンド

この機能に画面はない。変わるのは Console の出力と、環境変数だけ。

## 環境変数

| 名前 | 既定 | 内容 |
| --- | --- | --- |
| `OUTLOOK_ACCURACY_ENABLED` | 空（無効） | `1` のときだけ有効。天気の機能（`OUTLOOK_WEATHER_ENABLED`）が無効のとき、または `/outlook` を出す条件（`OutlookVisibility::isVisible()`）を満たさないときは、`1` でも無効 |

有効化は、運営者が検証記録に記録して行う（最初の日ごとの目安が出る前まで）。無効にすると、控えを残さず、足さない。過ぎた日の控えを消す処理は、無効のときも動く（FR-002）。すでにある控えと集計は、`app:outlook:purge --weather-only` で消すまで残る。

## app:outlook:weather-refresh（変更）

- 出力・終了コードは変えない。
- 予報の保存に成功した後、機能が有効なら、翌日の控えを残す。控えの失敗は、終了コードに影響しない（エラーログにクラスとコードだけ）。

## app:outlook:status（変更）

既存の出力の後に、機能が有効または集計の行があるときだけ、次を足す。

```text
 ----------------------- ------
  Accuracy record         yes
  Stage notes waiting     2
 ----------------------- ------

 ------------------------ --------- ----------- ------- -------------- ----------- ----------- ------------
  Settings                 Month     Direction   Stage   Counted days   Scheduled   Cancelled   Cancel rate
 ------------------------ --------- ----------- ------- -------------- ----------- ----------- ------------
  40-55-5000 / 0.02-0.05   2027-02   departure   few     12             84          1           1.2%
 ------------------------ --------- ----------- ------- -------------- ----------- ----------- ------------

Total
-----
  （Settings・Direction・Stage ごとの全期間の合計。同じ列）
```

- `Settings` は `scheme / scale`（設定値の指紋。結果を含まない）。
- 控えの行だけが残っているときも出す。読み取りに失敗したときは、機能が無効でもエラーを出す（既存の出力は隠さない）。

- 控えの内容（日付・段階）は出さない。出すのは行数だけ。
- 別の境目（`scheme`・`scale`）の行は、別の行として並べる。区別の表示は実装時に決める。
- 方向・段階・境目の組ごとの、全期間の合計の行も出す（spec の判断は、予定便数が 100 便に届いたかを月をまたいだ合計で見るため）。
- 割合は表示するだけ。見直しの判断（spec の「判断のしかた」）は運営者が行う。

## app:outlook:purge（変更）

- `--weather-only`：天気の区分ごとの集計に加え、`outlook_accuracy_count` と `outlook_stage_note` も消す。月ごとの集計は残す。
- 引数なし（全部）：2 テーブルも消す。
- 停止の順（deploy.md に書く）：`OUTLOOK_ACCURACY_ENABLED` を空にして `dc up -d` → 実行中の weather-refresh が終わるのを待つ（`flock /tmp/tkn-weather.lock true`）→ purge。refresh の実行中に purge すると、直後に控えが書き戻されるため。
- 許諾終了時の `app:timetable:purge` も、2 テーブルを消す（`DoctrineTimetableDataPurger::ENTITIES`）。
- 出力は、テーブルごとの削除行数に 2 行増える。
- `backups/` に残った分は、コマンドでは消えない。手で消す（deploy.md の停止の手順に書く）。
