# Optional AI study planning

AI generation defaults to disabled. The rule-based preview is available independently. Runtime values belong in the approved secret and configuration store.

| Setting | Default | Purpose |
| --- | --- | --- |
| `STUDY_PLANNER_AI_ENABLED` | `false` | Expose AI generation only with a valid provider, model, and credential. |
| `STUDY_PLANNER_AI_PROVIDER` | `openai` | Use the official OpenAI endpoint. Select `gemini` for the native Gemini endpoint or `openai-compatible` for an approved compatible endpoint. |
| `STUDY_PLANNER_AI_ENDPOINT` | Unset | Full HTTPS Chat Completions URL for the compatible provider. |
| `STUDY_PLANNER_AI_MODEL` | Unset | Approved model that supports strict JSON Schema output. |
| `STUDY_PLANNER_AI_API_KEY` | Unset | Server-only deployment secret. |
| `STUDY_PLANNER_AI_TIMEOUT_SECONDS` | `10` | Overall request timeout, capped at 20 seconds. |
| `STUDY_PLANNER_AI_MAX_OUTPUT_TOKENS` | `2048` | Completion token cap, bounded between 128 and 4,096. |

The student authorizes each AI request separately. The request contains a Malaysia-local start date, planning preferences, and up to 40 pending tasks described by temporary numeric references, due dates, priority and difficulty. Task titles remain local. The OpenAI adapter requests `store: false`. Confirm provider data retention, logging, and contractual treatment separately before enabling paid use.

The server requests structured JSON from each provider and independently validates the returned sessions. It computes breaks and resolves references against current owned pending tasks. Student and site-wide rate limits rely on the application cache. Use a shared atomic cache across application instances. The limits are three requests per student per minute and 100 site-wide per hour, with one provider attempt per accepted request.

Before enablement, approve the provider endpoint, model, privacy notice, retention terms, production secret handling, and provider-side spending limits. Verify availability, consent, correct labeling, timeout fallback, throttling, and the empty state using fake data and mocked responses first. Any later real provider smoke test needs separate approval.

Protocol reference [OpenAI Chat Completions](https://developers.openai.com/api/reference/resources/chat/subresources/completions/methods/create) and [Structured Outputs](https://developers.openai.com/api/docs/guides/structured-outputs).

## AI-4 synthetic comparison

Model and pricing documentation checked 30 November 2026. Provider documentation confirms API support. Project-level availability and real outputs still need an authorized smoke test.

| Provider setting | Exact model ID | Request and response | Standard USD per million text tokens |
| --- | --- | --- | --- |
| `openai` | `gpt-5.4-mini-2026-03-17` | `POST https://api.openai.com/v1/chat/completions`, strict `response_format.json_schema`, `choices[0].message.content` | $0.75 input, $4.50 output |
| `gemini` | `gemini-3.1-flash-lite` | `POST https://generativelanguage.googleapis.com/v1beta/models/gemini-3.1-flash-lite:generateContent`, `responseMimeType` and `responseJsonSchema`, candidate text parts | $0.25 input, $1.50 output including thinking |

OpenAI uses its documented default reasoning effort of none for this snapshot. Gemini uses `MINIMAL` thinking, which can still consume billable output tokens. Gemini uses a JSON Schema subset and has an announced shutdown on 7 May 2027. Both adapters require a complete response and enforce scheduling rules in Laravel. The application limits requests to 40 pending tasks, 180 sessions, 64 KiB of response data and a configurable cap of 128–4,096 completion tokens. The empty workload uses the local path without an API request.

Sources [OpenAI model](https://developers.openai.com/api/docs/models/gpt-5.4-mini), [OpenAI Chat Completions](https://developers.openai.com/api/reference/resources/chat/subresources/completions/methods/create), [Gemini model](https://aistudio.google.com/docs/models/gemini-3.1-flash-lite), [Gemini schema guide](https://aistudio.google.com/docs/structured-output), [Gemini pricing](https://aistudio.google.com/docs/pricing#gemini-3.1-flash-lite), and [Gemini lifecycle](https://aistudio.google.com/docs/deprecations#gemini-3-models).

### Run the offline comparison

Run `php tools/evaluate-study-plan.php` for the rule-based baseline across the ten fixed scenarios in `tools/study-plan-scenarios.php`. To score mock or previously captured **synthetic** output, run `php tools/evaluate-study-plan.php path/to/replays.json` once per model and keep the JSON reports for comparison. The evaluator uses local files and does not bootstrap Laravel.

Each replay file is a JSON object keyed by all ten scenario names. Each value is a list of one to 20 decoded model output objects, for example `{"sessions":[{"task_ref":0,"date":"2026-12-01","minutes":30}]}`. Use the zero-based task position in the scenario, its relative due-date offset from 2026-12-01 Malaysia time, and the fixture settings. Use `{"sessions":[]}` for the empty workload, which is a local control. Use JSON null for a captured failure without usable structured output. The evaluator exits 1 if any run is missing, rejected, or fails the workload accounting check.

The report shows structure, references, date/deadline compliance, separate study and break budget checks, application acceptance, and locally computed unscheduled minutes. Compare workload coverage and high-priority study minutes for plan quality. Supply repeated outputs for exact schedule consistency. A different valid schedule can still be useful. The model only returns sessions, and Laravel derives overdue and unscheduled work. A baseline or mocked pass measures the scoring and integration paths only.

### First live smoke test after approval

1. Confirm provider project access, current model lifecycle and pricing, and agree on provider data terms, a spend ceiling, and a request limit. Use an isolated, synthetic-only SPS instance. Keep shared and production AI disabled.
2. Set `STUDY_PLANNER_AI_PROVIDER` and `STUDY_PLANNER_AI_MODEL` to one matching pair above in that instance. Leave `STUDY_PLANNER_AI_ENDPOINT` unset for both native adapters. Supply `STUDY_PLANNER_AI_API_KEY` through the server's secret configuration. Start with `STUDY_PLANNER_AI_TIMEOUT_SECONDS=10` and `STUDY_PLANNER_AI_MAX_OUTPUT_TOKENS=2048`. Apply the same procedure independently for the other provider.
3. Only in that instance, temporarily set `STUDY_PLANNER_AI_ENABLED=true` and reload Laravel configuration. Use a synthetic student, complete mood check-in, create a small synthetic workload and consent explicitly. Check the AI label and record latency, token usage and schedule validity without logging requests or secrets. Duplicate equal comparisons across providers within the approved limits. The application allows up to three requests per student per minute, so pace the comparison accordingly.
4. Disable AI after the smoke test and reload configuration. Review results and obtain separate approval before allowing student use.

Budget estimates assume 1,000 uncached input tokens and 600 billable output tokens per request, including any thinking, at standard online rates. They exclude retries and tax. The approximate RM conversion uses RM4.12/USD, rounded from the [Bank Negara Malaysia 23 November 2026 exchange table](https://www.bnm.gov.my/Exchange%20Rates).

| Requests per provider | OpenAI | Gemini |
| ---: | ---: | ---: |
| 10 | $0.0345 / RM0.14 | $0.0115 / RM0.05 |
| 100 | $0.345 / RM1.42 | $0.115 / RM0.47 |
| 1,000 | $3.45 / RM14.21 | $1.15 / RM4.74 |
