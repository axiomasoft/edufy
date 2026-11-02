# Original Government approval 503: retained evidence search (2026-11-01)

> Correction2026-11-02: [browser-flow evidence and errata](c2-browser-relay-20261102/README.md) prove that the clock-sampling failure has outcome **not_applied**, not the original **unknown**. Earlier prose about matching outcomes was incorrect. One native-clock control passed1/1 and does not attribute the original operation. The dated evidence search below remains historical; no raw is relabeled.

## Disposition

**Cause unresolved. No closure claim or code change is supported.** The original failing run is `s203208740693_4` at revision `784da92f53a04a0cd472cecb5a8b03b8870c3a01`. Its positive documentary approval step returned HTTP 503 with `code=unavailable`, `outcome=unknown`, and `retryable=true`. The submitted Government operation ID **is known**: `d52c87f3-c237-42b2-8728-dda4961a78f5`. The internal Government failure **phase is unknown**, the prepared Files operation ID is unknown, and an operation-correlated **owner trace is absent**. A green repeat is not attribution.

The search was read-only. No test, Docker, gate, suite, or review was run. Paths below are retained artifacts, not new outputs. `M` means `/home/vostrikov/projects/edufy`; `R` means `M/storage/hybrid/government-locked-documentary-approval/runtime`; `C` means `M/storage/hybrid/c2/c2_20261031161912_retry/gdet/batch-1`. A path written with one of those prefixes expands to the stated absolute path.

## Original-run hits

| Path | SHA-256 | Provenance and finding |
| --- | --- | --- |
| `M/storage/hybrid/suite/s203208740693/tuple-4.json` | `ebf664329dbeb449b3e3bf9f19584742bacca173e65b78195a6a0be506ba77aa` | **Original run.** Revision `784da92f…`, 18 tests, 17 passed, 1 failed, runner exit 1. The retained assertion message begins with the 503 reply and is truncated after the Files receipt prefix. |
| `M/storage/hybrid/suite/s203208740693/batch.json` | `f308e3cea2358ed0f0f1b74d8db4e1ab0b15bc00d70912752e5ea802413e217d` | **Original batch.** Identifies tuple 4 as the failed `ReviewerPreparationOwnerTest` attempt; tuples 1–3 passed before it and tuple 5 passed after it. The batch was interrupted after those attempts. |
| `M/storage/hybrid/suite/s203208740693.timing.jsonl` | `4589d0fc9d7b4689e6ef0fbeee7f6072e2c5ff4e6f9749777187bdc9da003ccf` | **Original run included.** The 224 events for `s203208740693_4` show the runner starting at Unix `1793468157.621894`, the assertion child exiting 1 at `1793468226.090255`, and cleanup. These are harness spans, not Government phase or owner events. |
| `C/stdout.txt` | `4f6b309397c55a69392b0d5f9371ddebdae70196cc5829c1717aa88793336ed1` | **Original run, archived PHPUnit console output.** Lines 736–745 show the failing positive approval assertion at `ReviewerPreparationOwnerTest.php:180`: HTTP 503 versus expected 200, with the full diagnostic JSON printed. No `gdet.owner_failure` or owner-side phase is present in this output. |
| `R/s203208740693_4-positive-checkpoint.json` | `bf2d3402b38227cc0d2eb9a64df293a9852c35b3ae38790430efb981608a4101` | **Original run, same failing test step.** Full saved diagnostic: reply operation ID `d52c87f3…`, `intents: []`, and Files inspect `receipts: []`, `commands: []`, `bindings: 0`. This restores the part truncated from the tuple's assertion text. |
| `C/command.txt` | `25da1c6339471074db9cf77b9b61eef5f9bfca9510182c272fe6a74dafdb4433` | **Original batch provenance.** Records the suite batch invocation. |
| `C/started.txt` | `1626d42f03ffb5ee2b2670665686acc305c0c077e9081c481b2ac9c02cbcd1af` | **Original batch provenance.** Started `2026-10-31T17:32:08Z`. |
| `C/finished.txt` | `8dcd7bff63c7510ed62cea14625c3e112a865f04a03daff81340088031eca5a8` | **Original batch provenance.** Finished `2026-10-31T17:39:33Z`. |
| `C/exit.txt` | `9d9b18720961e9b4689fd763b85e7b6f36160ccd3a8a1c9ddc5103bb0f66c396` | **Original batch provenance.** Exit 143 for the interrupted batch, separate from tuple 4's runner exit 1. |
| `C/stderr.txt` | `9dd8be8f03f6a1de2cfc711d9330741e05c6dc0f7c89a09f09a4c8189b65faee` | **Original batch.** Container creation/progress only; no owner failure response. |

At the historical revision, `modules/government/Government/tests/Feature/Vetting/ReviewerPreparationOwnerTest.php:173-180` posts `$s` as `operation_id`, records `positive-checkpoint` from the reply, `VettingApprovalIntent::query()->get()`, and Files `inspect`, then asserts HTTP 200. Thus `d52c87f3…` is the submitted Government operation, and the empty arrays are the test's actual snapshot at that point. They do not identify why the reply was 503. In particular, the snapshot does not prove an Identity failure, a Files failure, a database wait, or which Government phase returned the error.

### Other sidecars from the original run

Every file below has the `s203208740693_4` prefix under `R` and belongs to the **original run**, but to a different scenario or checkpoint in the same test class. None joins the failing positive operation `d52c87f3…` to an owner failure. The `T08` request has another operation ID; the lost-reply, lock, status, and rollback files describe their named negative scenarios and cannot be assigned to the positive 503.

| Path | SHA-256 | Path | SHA-256 |
| --- | --- | --- | --- |
| `R/s203208740693_4-T06-current-authority.json` | `e01b41f7135fddb52064addbc74db85107e1d46119633d0b8b1d2b00ea2a2929` | `R/s203208740693_4-T08-actual-request.json` | `f5735c8533a893938fae65b899525ea1cd1ce6bb35cdd6cb487cb4eee93f1e4d` |
| `R/s203208740693_4-T09.json` | `c7c2a1f2285d724caa927f2b573fa153c5e1b161dd8f9c3cee0f3fb2bab7a110` | `R/s203208740693_4-T10-fence.json` | `078564007451ff99a4fdcbf07b309c8958d55b8b51287eecc11ce8c336f6d14e` |
| `R/s203208740693_4-T11-k2-negative.json` | `7dea76ed62aa4a3a18aecc00adb0fadb244860c917b6c41fafdaa932b459555c` | `R/s203208740693_4-T11-real-rebind.json` | `9f1e5a29f4dd08be02d11ce38afed6f13d8900153999a5e9b4f9e8de3f4798b4` |
| `R/s203208740693_4-T11-resubmit.json` | `7088b6cd31c58f7c35eaee5feb0c467740a691ab9807c3216096530e15ebdf13` | `R/s203208740693_4-T14-credential-policy.json` | `0c8b155b3a68d6075d16adee45ec2a8e05de9aa67111002e247e2dd1d62d5461` |
| `R/s203208740693_4-T14-late-response.json` | `765e0b511e7b5211fa25edffdb4af3901c5b6e66b6c0353c2743e682f01f3d8a` | `R/s203208740693_4-T14-real-lock.json` | `543d60088fe623175818c3e06f5f7c4aad4e378bfcd49087751252bc1c402c1b` |
| `R/s203208740693_4-T14.json` | `66eec2656bc7b632fc4644b10a0afc130d2ee082bcbce05487a15ff9497572d4` | `R/s203208740693_4-T15-atomic-effect.json` | `362ead1a83426143c86dfb88ec655060241c51021a089eb413e9c67e9f761067` |
| `R/s203208740693_4-T16.json` | `c76431171d1cc1974a517022a5fee2f97e9574214751f6229e660d6aff3068de` | `R/s203208740693_4-lost-reply-diagnostic.json` | `84f3375c6a4d440b19f4006c28351b238e1c5924993745349b13efffc775969f` |
| `R/s203208740693_4-rebind-diagnostic.json` | `49c7e7a2b5afe0674eca6a590221c8f10775c3b2c97af5b30f83157b27440b23` | `R/s203208740693_4-rollback-ready-for-http.json` | `94fa284e63cae18e32e99b1b4c3dc90cec4f78bbc1309fd13ae375f4ebfc496e` |
| `R/s203208740693_4-snapshot-case_id.json` | `17003d94cee21ac68ae570aad7e630ef4ffc107f27ac6337d1fe6fd32920efb4` | `R/s203208740693_4-snapshot-prescreen_completed.json` | `ee1930e57aabf610bc6950a24a4d0fb6326ad1c6c43fd86afc779cf2815e0f53` |
| `R/s203208740693_4-snapshot-request_id.json` | `17003d94cee21ac68ae570aad7e630ef4ffc107f27ac6337d1fe6fd32920efb4` | `R/s203208740693_4-snapshot-submitted_by.json` | `17003d94cee21ac68ae570aad7e630ef4ffc107f27ac6337d1fe6fd32920efb4` |
| `R/s203208740693_4-status-negative.json` | `6b3ac059422d234f31a656119606eb253c1a38dc4534171db7e3203c7341558d` | — | — |

## Searched classes with no original-run hit

| Class | Original-run result | Search boundary |
| --- | --- | --- |
| JUnit XML or harness `phpunit.xml` for `s203208740693_4` | **ABSENT**. The archived `C/stdout.txt` is the original PHPUnit console output, not JUnit XML. | The suite tree, `apps/government/storage/framework/testing/runs`, and retained diagnostic run directories contain no XML with the original run ID. The currently retained Government testing runs are `b31govu` and `g20261031195632_81d0b9a2_1`. |
| Government `gdet.owner_failure`, phase marker, or original Government owner log | **ABSENT**. The test step is known; its internal failure phase is not. | No original operation ID or run ID in accessible owner logs/diagnostics. The original timing file records only runner/harness spans. |
| Files owner log or operation-correlated Files prepare/status result | **ABSENT**. The original checkpoint's Files `inspect` snapshot is present, but it is not an owner log or response trace. | Main checkout app logs and retained diagnostic owner logs; no log for original run/process. |
| Identity fixture or authorization timing for original process | **ABSENT**. | Main checkout and retained diagnostic directories; only later diagnostic Identity logs are retained. |
| Database wait or lock snapshot for original process | **ABSENT**. | Suite tree and retained diagnostics. Original-run `T14-real-lock` is a different test scenario, not a wait snapshot for this 503. |

The generic `M/storage/logs/laravel.log` (SHA-256 `b387202e8073787b6898b2e77286a57c72166f81711f78c27c7f1f87c1da3016`) had no original run ID, operation ID, `gdet.owner_failure`, or entries in the original 17:35–17:37 UTC window. The app-specific `apps/government`, `apps/files`, and `apps/identity` `storage/logs` directories contain no owner log files. A broad search could not enter `M/storage/framework/testing/assembled` (mode `0700`, owner UID 33); the absence findings above are limited to the accessible named retained roots.

## Later diagnostic hits excluded from attribution

`D` means `/home/vostrikov/projects/.edufy-gdet-isolated/storage/hybrid/gdet-diagnostic/g20261101043050_7276f264/g20261101043050_7276f264_4`. This diagnostic was run later at candidate `5717d7ca18b2caa0df8e87bdc0816b16d5f76bd0`, not the original revision. Its `files_prepare` event names operation `3be5b708-d6ae-4fe8-93b9-93b312089e3a`, not `d52c87f3…`; its JUnit failure is a different test case. The later Files and Identity owner logs have no original operation ID. These paths are included to prevent a false join:

| Path | SHA-256 | Provenance |
| --- | --- | --- |
| `D/runner.txt` | `d7a63c2e23d636f30e9837d4552c31202048d251371b4541d5edca69e4cd97e3` | **Later run**; `gdet.owner_failure` at line 165 is for operation `3be5b708…`. |
| `D/junit.xml` | `68ed1c45cab18407467954740a78833f2755b11e5fd79b21eb4faaa32f921eb0` | **Later run**, different failed test. |
| `D/owner-government.log` | `e14108ae60ff409ad9428adc9b63999bd69e726f0ba063a7a39649892dff7681` | **Later run**, no original operation ID. |
| `D/owner-files.log` | `0361769a513050f4eab7c299a2aa431ddd4c4f5bbd1f42fb9a9ef305eff47b1c` | **Later run**, no original operation ID or matching Files failure body. |
| `D/owner-identity.log` | `9d9fe847f20b488039c7245a78104537ec5780743fd297f825317b89ca84a22e` | **Later run**, no original Identity timing. |
| `M/storage/hybrid/gdet-diagnostic/g20261031195632_81d0b9a2/campaign-summary.json` | `1f32f7a08bc0c8b6c82eba814fb705b4532898cda5a5bca35df63c779d54a24e` | **Later run** at `5717d7ca…`, started `19:56:32Z`, after the original batch. |
| `M/storage/hybrid/gdet-cause-worktree/storage/hybrid/gdet-diagnostic/g20261101045404_72aed52a/campaign-summary.json` | `f2fd43ca3bc8d6a0b13f01829d7c7cc3aba199dcae36463ebcd5fab0141681ba` | **Later passing pair** at `5717d7ca…`; cause recorded unresolved. |
| `M/storage/hybrid/gdet-cause-worktree/storage/hybrid/gdet-diagnostic/g20261101045939_8df92070/campaign-summary.json` | `c0f77419b6d0f7b653838737291e3df41aaa4e63addb84303b39a9625f55ed21` | **Later eight-pass campaign** at `5717d7ca…`; cause recorded unresolved. |

The prepared-retry correction and later passing campaigns are separate evidence. Neither is the original trace. The retained original artifacts establish the HTTP symptom, the Government operation ID, and the empty saved intent/Files snapshot. They do **not** prove a single cause, so there is no evidence-grounded code change to propose and no basis to close the original RED.
