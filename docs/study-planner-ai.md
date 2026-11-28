# Optional AI study planning

AI generation defaults to disabled. The rule-based preview is available independently. Runtime values belong in the approved secret and configuration store.

| Setting | Default | Purpose |
| --- | --- | --- |
| `STUDY_PLANNER_AI_ENABLED` | `false` | Expose AI generation only with a valid provider, model, and credential. |
| `STUDY_PLANNER_AI_PROVIDER` | `openai` | Use the official OpenAI endpoint. Select `openai-compatible` for an approved compatible endpoint. |
| `STUDY_PLANNER_AI_ENDPOINT` | Unset | Full HTTPS Chat Completions URL for the compatible provider. |
| `STUDY_PLANNER_AI_MODEL` | Unset | Approved model that supports strict JSON Schema output. |
| `STUDY_PLANNER_AI_API_KEY` | Unset | Server-only deployment secret. |
| `STUDY_PLANNER_AI_TIMEOUT_SECONDS` | `10` | Overall request timeout, capped at 20 seconds. |
| `STUDY_PLANNER_AI_MAX_OUTPUT_TOKENS` | `2048` | Completion token cap, bounded between 128 and 4,096. |

The student authorizes each AI request separately. The request contains a Malaysia-local start date, planning preferences, and up to 40 pending tasks described by temporary numeric references, due dates, priority and difficulty. Task titles remain local. The adapter requests `store: false`. Confirm provider data retention, logging, and contractual treatment separately before enabling paid use.

The server uses a strict Chat Completions schema and independently validates the returned sessions. It computes breaks and resolves references against current owned pending tasks. Student and site-wide rate limits rely on the application cache. Use a shared atomic cache across application instances. The limits are three requests per student per minute and 100 site-wide per hour, with one provider attempt per accepted request.

Before enablement, approve the provider endpoint, model, privacy notice, retention terms, production secret handling, and provider-side spending limits. Verify availability, consent, correct labeling, timeout fallback, throttling, and the empty state using fake data and mocked responses first. Any later real provider smoke test needs separate approval.

Protocol reference [OpenAI Chat Completions](https://developers.openai.com/api/reference/resources/chat/subresources/completions/methods/create) and [Structured Outputs](https://developers.openai.com/api/docs/guides/structured-outputs).
