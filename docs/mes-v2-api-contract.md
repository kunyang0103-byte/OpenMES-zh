# OpenMES v2 SPA and JSON BFF contract

This contract defines the React 19 SPA and its Laravel browser-facing API. The repository baseline is `dbee7d91`. The endpoint tables are normative for v2. The source links identify the current implementation to reuse, including legacy controllers that render Inertia pages or redirect. The BFF, formal vouchers, bad-part cases, structured station inspection, mid-route SN action, mobile photo grants and staffing imports require implementation. Existing `/api/v1/*` integrations keep their own wire formats.

## URL ownership and navigation

`/mes` and `/mes/*` serve the SPA. `Caddyfile:20` opens the shared routing block and the `/app/*` handler at line 25 proxies Reverb WebSockets. `/api/mes/v1/*` belongs to the same-origin Laravel BFF and must resolve before the SPA fallback. `/station-terminal/*` belongs to the existing fixed-terminal transport and the extensions defined below. [Caddy routing](../Caddyfile#L20) · [Web routes](../backend/routes/web.php) · [Integration API routes](../backend/routes/api.php)

| # | Core page | URL and scope |
| --- | --- | --- |
| 1 | Products and routes | `/mes/engineering/products` · products, revisions, templates, route steps and BOM |
| 2 | Engineering resources | `/mes/engineering/resources` · lines, workstations, capabilities and action libraries |
| 3 | Work orders | `/mes/planning` · order list, release and unlaunched-quantity changes |
| 4 | Receiving | `/mes/warehouse/receiving` · delivery intake and opening stock |
| 5 | Material vouchers | `/mes/warehouse/issues` · requests, ERP preparation lists, issue, receipt, returns and substitutes |
| 6 | Inventory | `/mes/warehouse/inventory` · raw, finished goods, bins and ERP reconciliation |
| 7 | Traveler | `/mes/orders/{id}/traveler` · order and per-unit route execution context |
| 8 | Preassembly | `/mes/preassembly` · subassembly work orders, handoff, inventory and allocation |
| 9 | IQC | `/mes/quality/iqc` · inbound inspections, plans and sampling |
| 10 | Quality | `/mes/quality/cases` · approvals, containment, bad parts, rework, scrap and FQC |
| 11 | Shipping | `/mes/shipping` · dispatch and loading/confirmation |
| 12 | Trace | `/mes/trace` · explicit `internal` and `after-sales` views |
| 13 | Fixed terminal | `/mes/terminal` · fullscreen badge-authenticated station work |
| 14 | Wallboard | `/mes/wallboard` · fullscreen shift and line display with staffing |

Account entry is `/mes/login`, with 2FA and forced password change as states of that page. Administration is `/mes/settings`. A delegated photo upload opens `/mes/mobile-upload#token=<token>` on the mobile browser. These are auxiliary screens outside the core page count.

### Five Zero-Jump Laws

1. Mount one persistent `MesShell` for application pages. `/mes/terminal` and `/mes/wallboard` are the two fullscreen application routes. Login and the mobile capture link are standalone entry flows.
2. Group headers only toggle their child links. Toggling a group preserves the selected page, its URL, and its state.
3. Resolve the requested area and trace view explicitly. An inaccessible area shows a 403 in place and an unknown target shows a 404 in place. Internal trace and After-Sales have independent lookups and permissions. A miss in either view stays there.
4. Switching units in the traveler changes the unit while preserving `tab`, order, and applicable filters. A tab with no data shows an empty state for the new unit. Browser history restores the selected unit and tab.
5. Show writes in the current page, tab, or terminal step. Keep the form or scanner usable, show pending, success and field errors there, refresh only the affected data, and preserve the user's draft on conflict. Completion can present an explicit next action for the operator to choose.

## HTTP, authorization and schema conventions

- Use `Accept: application/json` for JSON and same-origin cookies (`credentials: 'same-origin'`). Run the BFF through Laravel's `web` session and CSRF middleware with Sanctum stateful web authentication for protected routes. Use `GET /csrf-token` followed by `X-CSRF-TOKEN` on unsafe methods including login, PIN, 2FA and logout. A same-origin client may instead use the decoded `XSRF-TOKEN` cookie in `X-XSRF-TOKEN`. Refresh CSRF after a session rotation. Machine, ERP and legacy token clients use their existing transport.
- Return `{ "ok": true, "data": ..., "message"?: string, "meta"?: {...} }`. Each table describes `data`, with HTTP 200 unless a different status is shown. Empty success is `data: null`. Lists explicitly marked `Page<T>` return `data: T[]` with `meta: {page,per_page,total,last_page}`. Default `page=1`, `per_page=25`, maximum 100. Each `List` query supports these two keys plus optional `q` (maximum 120 characters). Use a stable sort with `id` as tie-breaker. A plain array response has no pagination.
- All `/api/mes/v1/*` outcomes use the declared HTTP status and media type. Middleware, framework exceptions and legacy adapters must produce JSON for errors regardless of `Accept`, including for binary download requests. HTTP 302 and `Location`-based navigation are forbidden. `GET /csrf-token`, auth, terminal, mutable work views and all evidence responses use `Cache-Control: private, no-store`.
- Actor, tenant, terminal binding, permissions, route version and audit metadata come from the server. Recheck policy and tenant membership on every mutation and follow every nested ID back to its parent. The BFF gives 404 for missing or cross-tenant records and 403 for policy denial in visible scope. Menu visibility and `allowed_actions` are UI hints. Mutations also check line access, station/route craft qualification, inventory/quality state and separation of duties where applicable.
- Commands marked `Key` require an `Idempotency-Key` header containing a UUID. Persist a receipt scoped to tenant, actor, method, path and key, with a digest of normalized fields and file SHA-256 when applicable. Replay the committed result for the same command. A different input with the same key yields 409 `IDEMPOTENCY_MISMATCH`. Route draft save, work-order plan adjustments, terminal operations and preassembly have the request identities in their own rows. Domain checks and ledger changes run in a transaction with appropriate row locks. Use the same key to recover an uncertain result and a fresh key after correcting input. Treat ERP queue acceptance separately from ERP acknowledgment.
- Shape notation is structural. `field?` is optional, `T|null` is nullable and `A[]` is an array. Quoted alternatives are literal values. `Patch<T>` accepts a nonempty subset of writable fields. `Id` is a positive safe JSON integer, `Count` a nonnegative safe integer, `Qty` is a nonnegative decimal **string** with up to three fractional digits, and `Qty+` is positive. `Date` is `YYYY-MM-DD` in the plant calendar and `Time` is RFC 3339 with offset. `S(n)` is a nonempty string of at most `n` characters, `KeyId` matches `^[a-z][a-z0-9_]{0,39}$`, `ULID` is a 26-character Crockford ULID, `Sha256` is 64 lowercase hex characters, `UUID` is a UUID string and `Token` is an opaque string. `URL` is a same-origin path, except a mobile share URL can be absolute on the same origin. `—` means no query or body. Write bodies accept only declared fields. Read fields without `?` are always present. Collections use empty arrays for no results. Lists with enums check the literal values from the corresponding response schema. The named media types in download rows describe the raw success response body.

| Status | Exact error body and meaning |
| --- | --- |
| 401 | `{ok:false,code:"UNAUTHENTICATED",message:string}` · absent, incomplete, expired or invalid session/grant. Invalid password/PIN uses this generic error. |
| 403 | `{ok:false,code:"FORBIDDEN",required_permissions:string[],message?:string}` · missing grants or failed scope/qualification. An empty array is valid for actor or resource eligibility failures. |
| 404 | `{ok:false,code:"NOT_FOUND",message:string}` · unknown endpoint, resource or requested trace target. |
| 409 | `{ok:false,code:string,message:string,details?:{current_token?:Token,current_version?:Count,current_revision?:Count,current_status?:string,resource_id?:Id,blocking_codes?:string[]}}` · stale route, approval, station focus, preview or signature, invalid state transition or conflicting receipt. Stable codes include `STALE_DRAFT`, `STALE_FINGERPRINT`, `STALE_PREVIEW`, `STALE_STATION`, `STALE_SIGNATURE`, `STATE_CONFLICT` and `IDEMPOTENCY_MISMATCH`. |
| 419 | `{ok:false,code:"CSRF_MISMATCH",message:string}` · refresh the token and check the current actor before retrying. |
| 422 | `{ok:false,message:string,errors:Record<string,string[]>}` · key paths use dot notation such as `rows.0.received_qty`. Use `_` for a form-level error. |
| 429 | `{ok:false,code:"RATE_LIMITED",message:string,retry_after:Count}` · seconds until retry, also sent as `Retry-After`. |
| 500 | `{ok:false,code:"SERVER_ERROR",message:string}` · redact stack traces, infrastructure details and submitted secrets. |

Common shapes used below:

```text
ActorRef = {id:Id,name:string}
CodeRef = {id:Id,code:string,name:string}
Evidence = {id:Id,filename:string,media_type:string,bytes:Count,sha256:Sha256,url:URL,uploaded_at:Time}
AuditRef = {created_at:Time,created_by:ActorRef,updated_at:Time}
JobStatus = {id:Id,kind:string,status:"queued"|"running"|"succeeded"|"failed",
             queued_at:Time,started_at:Time|null,finished_at:Time|null,message:string|null}
Challenge = {challenge:Token,expires_at:Time,methods:("pin"|"password")[]}
Credential = {quality_challenge:Token,quality_method:"pin"|"password",quality_credential:S(512)}
Signature = {id:ULID,role:"self"|"mutual"|"quality",by:ActorRef,signed_at:Time}
```

## Auth and session

| Method | Path relative to `/api/mes/v1` | Request | Response data |
| --- | --- | --- | --- |
| GET | `/me` | — | `Session` |
| GET | `/csrf-token` | — | `{csrf_token:Token,pin_enabled:boolean}` |
| POST | `/auth/login` | `{username:S(255),password:S(512),remember?:boolean}` | `AuthResult` |
| POST | `/auth/pin` | `{username:S(255),pin:string}` · exactly six digits | `AuthResult` |
| POST | `/auth/2fa` | `{code:string}` (six digits) or `{recovery_code:S(255)}` · exactly one | `AuthResult` |
| POST | `/auth/logout` | `{}` | `null` |
| POST | `/auth/change-password` | `{current_password:S(512),new_password:S(512),new_password_confirmation:S(512)}` · minimum eight for the new password | `Session` |

```text
Session = {user:{id:Id,username:string,name:string},tenant_id:Id|null,roles:string[],permissions:string[],
           default_path:URL|null,force_password_change:boolean}
AuthResult = {state:"two_factor_required",session:null} |
             {state:"authenticated"|"password_change_required",session:Session}
```

Keep pending 2FA in the regenerated server session. `/me` returns 401 while 2FA is pending. On successful password/PIN/2FA login regenerate the authenticated session and update last login. Consume a recovery code once. Resolve `default_path` to an authorized `/mes` route using the existing role precedence. A valid forced-change session can read `/me` and CSRF and can change password or log out. Other BFF calls return 403 until the password changes. Invalidate the web session on logout. Reuse configured password rules and PIN feature flag and enforce legacy rate ceilings of 10 password attempts and 5 PIN or 2FA attempts per minute. [Web auth](../backend/app/Http/Controllers/Web/AuthController.php) · [2FA challenge](../backend/app/Http/Controllers/Web/TwoFactorChallengeController.php)

## Engineering

`execution.engineer` and the master-data resource policies govern writes. Route readers may have `execution.engineer` or `execution.quality`. Approval requires `execution.quality` and publish requires `execution.engineer`. Product revisions and their lifecycle are distinct from route versions. Master-data lists include inactive rows unless filtered. References for new work must be active and in tenant scope. [Route controller](../backend/app/Http/Controllers/Web/Operator/RouteDesignController.php) · [Execution grants](../backend/app/Services/Execution/Execution.php) · [Product revision model](../backend/app/Models/ProductRevision.php)

| Method | Path relative to `/api/mes/v1/engineering` | Request | Response data |
| --- | --- | --- | --- |
| GET | `/products` | `List & {is_active?:boolean}` | `Page<Product>` |
| POST | `/products` | `ProductInput` | `Product` · 201 |
| GET | `/products/{id}` | — | `Product & {revisions:Revision[]}` |
| PATCH | `/products/{id}` | `Patch<ProductInput>` | `Product` |
| GET | `/products/{id}/revisions` | `List & {lifecycle_status?:RevisionState}` | `Page<Revision>` |
| POST | `/products/{id}/revisions` | `RevisionInput` | `Revision` · 201 |
| GET | `/revisions/{id}` | — | `Revision` |
| PATCH | `/revisions/{id}` | `Patch<RevisionInput>` | `Revision` |
| POST | `/revisions/{id}/release` | `{}` | `Revision` |
| POST | `/revisions/{id}/obsolete` | `{}` | `Revision` |
| GET | `/products/{id}/templates` | `List & {is_active?:boolean}` | `Page<Template>` |
| POST | `/products/{id}/templates` | `TemplateInput` | `Template` · 201 |
| GET | `/templates/{id}` | — | `Template` |
| PATCH | `/templates/{id}` | `Patch<TemplateInput>` | `Template` |
| GET | `/materials` | `List & {is_active?:boolean}` | `Page<Material>` |
| POST | `/materials` | `MaterialInput` | `Material` · 201 |
| PUT, PATCH | `/materials/{material}` | `Patch<MaterialInput>` | `Material` |
| POST | `/materials/{material}/toggle-active` | — | `Material` |
| DELETE | `/materials/{material}` | — | `{id:Id,deleted:true}` |
| GET | `/material-types` | `List` | `Page<MaterialType>` |
| POST | `/material-types` | `MaterialTypeInput` | `MaterialType` · 201 |
| PUT, PATCH | `/material-types/{materialType}` | `Patch<MaterialTypeInput>` | `MaterialType` |
| DELETE | `/material-types/{materialType}` | — | `{id:Id,deleted:true}` |
| GET | `/unit-aliases` | `List` | `Page<UnitAlias>` with `meta.known_units:string[]` |
| POST | `/unit-aliases` | `UnitAliasInput` | `UnitAlias` · 201 |
| PUT, PATCH | `/unit-aliases/{unitAlias}` | `Patch<UnitAliasInput>` | `UnitAlias` |
| DELETE | `/unit-aliases/{unitAlias}` | — | `{id:Id,deleted:true}` |
| GET | `/templates/{id}/bom` | `List & {template_step_id?:Id}` | `Page<BomItem>` |
| POST | `/templates/{id}/bom` | `BomInput` | `BomItem` · 201 |
| PATCH | `/templates/{id}/bom/{item}` | `Patch<BomInput>` | `BomItem` |
| DELETE | `/templates/{id}/bom/{item}` | — | `{id:Id,deleted:true}` |
| POST | `/templates/{id}/bom/import-preview` | multipart `{file:File}` · CSV, XLSX or XLS, up to 10 MiB | `{token:Token,expires_at:Time,rows:BomImportRow[],can_import:boolean}` |
| POST | `/templates/{id}/bom/import` | `Key`, `{token:Token}` | `{created:Count,updated:Count,items:BomItem[]}` |
| GET | `/lines` | `List & {is_active?:boolean}` | `Page<Line>` |
| POST | `/lines` | `LineInput` | `Line` · 201 |
| GET | `/lines/{id}` | — | `Line` |
| PATCH | `/lines/{id}` | `Patch<LineInput>` | `Line` |
| GET | `/workstations` | `List & {line_id?:Id,is_active?:boolean,capability_id?:Id}` | `Page<Station>` |
| POST | `/workstations` | `StationInput & {line_id:Id}` | `Station` · 201 |
| GET | `/workstations/{id}` | — | `Station` |
| PATCH | `/workstations/{id}` | `Patch<StationInput>` | `Station` |
| GET | `/capabilities` | `List & {is_active?:boolean}` | `Page<Capability>` |
| POST | `/capabilities` | `CapabilityInput` | `Capability` · 201 |
| PATCH | `/capabilities/{id}` | `Patch<CapabilityInput>` | `Capability` |
| GET | `/standard-actions` | `List & {kind?:ActionKind,segment_id?:Id}` | `Page<ActionVersion>` |
| POST | `/standard-actions` | `ActionInput` | `ActionVersion` · 201 |
| POST | `/standard-actions/{segment}/versions` | `ActionInput` | `ActionVersion` · 201 |
| GET | `/operation-templates` | `List` | `Page<OperationTemplate>` |
| POST | `/revisions/{id}/operation-templates` | `{name:S(120),step:RouteStep}` | `OperationTemplate` · 201 |
| DELETE | `/operation-templates/{id}` | — | `{id:Id,deleted:true}` |
| GET | `/revisions/{id}/route` | `{version?:Count}` · default 0 for current draft | `RouteView` |
| GET | `/revisions/{id}/route/options` | — | `RouteOptions` |
| POST | `/revisions/{id}/route/draft` | `{version?:Id}` · source published version, defaults to latest, then template seed | `Draft` · 201 |
| PUT | `/revisions/{id}/route/draft` | `{token:ULID,request_id:S(64),design:RouteDesign}` | `{draft:Draft,save:{request_id:S(64),previous_token:ULID,token:ULID}}` |
| GET | `/revisions/{id}/route/draft/receipts/{request_id}` | — | `SaveReceipt` |
| DELETE | `/revisions/{id}/route/draft` | `{token:ULID}` | `{revision_id:Id,draft:null}` |
| POST | `/revisions/{id}/route/validate` | `{design:RouteDesign}` | `RouteInspection` |
| GET | `/revisions/{id}/route/inspection` | `{token:ULID}` | `RouteInspection` |
| POST | `/revisions/{id}/route/approve` | `{token:ULID,fingerprint:Sha256}` | `{draft:Draft,inspection:RouteInspection}` |
| POST | `/revisions/{id}/route/publish` | `{token:ULID}` | `{revision_id:Id,version:Id,published_at:Time,fingerprint:Sha256,frozen:FrozenRoute}` · 201 |

```text
ProductInput = {code:S(50),name:S(255),description?:string|null,unit_of_measure?:S(20)|null,is_active?:boolean}
Product = {id:Id,code:string,name:string,description:string|null,unit_of_measure:string|null,is_active:boolean}
RevisionState = "draft"|"released"|"obsolete"
RevisionInput = {revision_code:S(50),process_template_id?:Id|null,description?:S(255)|null,
                 change_reason?:S(255)|null,external_ref?:S(255)|null,effective_from?:Date|null,effective_to?:Date|null}
Revision = {id:Id,product_type_id:Id,revision_code:string,lifecycle_status:RevisionState,
            process_template_id:Id|null,description:string|null,change_reason:string|null,external_ref:string|null,
            effective_from:Date|null,effective_to:Date|null}
TemplateInput = {name:S(255),version?:Id,is_active?:boolean}
Template = {id:Id,product_type_id:Id,name:string,version:Id,is_active:boolean,
            steps:{id:Id,name:string,number:Id,workstation_id:Id|null}[]}
TrackingType = "none"|"batch"|"serial"
MaterialInput = {code:S(50),name:S(255),description?:string|null,material_type_id?:Id|null,unit_of_measure?:S(20),
                 tracking_type?:TrackingType,default_scrap_percentage?:number,is_active?:boolean}
Material = CodeRef & {description:string|null,material_type_id:Id|null,unit_of_measure:string,
                      tracking_type:TrackingType,default_scrap_percentage:number|string,is_active:boolean}
MaterialTypeInput = {code:S(30),name:S(100)}
MaterialType = CodeRef & {read_only:boolean}
UnitAliasInput = {alias:S(20),unit:S(20)}
UnitAlias = UnitAliasInput & {id:Id}
BomQuantity = positive decimal string with up to four fractional digits
BomComponent = {material_id:Id,product_type_id?:null} | {product_type_id:Id,material_id?:null}
BomBasis = "unit"|"carton"|"pallet"
BomInput = BomComponent & {template_step_id?:Id|null,quantity_per_unit:BomQuantity,per?:BomBasis,
                          scrap_percentage?:number,consumed_at?:"start"|"during"|"end",sort_order?:Count,notes?:string|null}
BomItem = {id:Id,process_template_id:Id,material:CodeRef|null,product_type:CodeRef|null,template_step_id:Id|null,
           quantity_per_unit:BomQuantity,per:BomBasis,scrap_percentage:number,consumed_at:"start"|"during"|"end",
           sort_order:Count,notes:string|null}
BomImportRow = {row:Id,action:"create"|"update"|"error",item:BomInput|null,errors:Record<string,string[]>}
LineInput = {code:S(50),name:S(255),description?:string|null,is_active?:boolean,planning_efficiency_pct?:number|null}
Line = {id:Id,code:string,name:string,description:string|null,is_active:boolean,planning_efficiency_pct:number|null}
StationInput = {code:S(50),name:S(255),is_active?:boolean,workstation_type_id?:Id|null,capability_ids?:Id[]}
Station = {id:Id,line_id:Id,code:string,name:string,is_active:boolean,workstation_type_id:Id|null,capability_ids:Id[]}
CapabilityInput = {code:S(50),name:S(255),description?:string|null,is_active?:boolean}
Capability = {id:Id,code:string,name:string,description:string|null,is_active:boolean,scope:"system"|"tenant"}
ActionKind = "order_preparation"|"unit_label_confirm"|"material_bind"|"instruction"|"timed_operation"|
             "device_test"|"record_field"|"check_item"|"pack_to_stock"|"finish_step"|"inspection_sheet"|"bind_final_sn"
ActionInput = {code:S(60),name:S(120),kind:ActionKind,description?:S(1000)|null,parameters?:ActionParameters}
ActionVersion = ActionInput & {id:Id,segment_id:Id,version:Id,requires_unit_trace:boolean}
ActionParameters = {text:S(1500)} for preparation or instruction, {label:S(100)} for record_field or check_item,
                   InspectionSheet for inspection_sheet, BindFinalSn for bind_final_sn, {} for other kinds
OperationTemplate = {id:Id,name:string,step:RouteStep}
Draft = {token:ULID,design:RouteDesign}
SaveReceipt = {request_id:S(64),previous_token:ULID,token:ULID}
RouteView = {revision:Revision,draft:Draft|null,published:FrozenRoute|null,selected_version:Count,
             versions:{version:Id,source:"erp"|"trial",published_at:Time}[]}
RouteOptions = {lines:Line[],stations:Station[],capabilities:Capability[],crafts:{id:Id,name:string}[],
                materials:CodeRef[],erp_ref:string|null,erp_rows:(FrozenBom & {key:KeyId})[],
                actions:ActionVersion[],operation_templates:OperationTemplate[]}
RouteInspection = {valid:false,errors:Record<string,string[]>} |
                  {valid:true,requires_quality:boolean,fingerprint:Sha256,reviewed:boolean,
                   from_previous:boolean,may_publish:boolean,may_approve:boolean,frozen:FrozenRoute}
RouteDesign = {title?:S(120)|null,notes?:S(1500)|null,line_id?:Id|null,source:"erp"|"trial",
               trial_ref?:S(120)|null,fqc?:S(200)[]|null,steps?:RouteStep[]|null,graph?:Graph,bom?:RouteBom[]|null}
RouteStep = {id:KeyId,name?:S(120)|null,number?:Id|null,depends_on?:KeyId[]|null,station_id?:Id|null,
             capability_id?:Id|null,craft_id?:Id|null,responsible?:S(100)|null,
             class?:"general"|"important"|"key"|"special"|null,ipqc_every?:Count|null,
             actions?:RouteAction[]|null,quality_disposition?:DispositionRule|null}
RouteAction = {id:KeyId,action_version_id?:Id|null,parameters?:ActionParameters,depends_on?:KeyId[]|null,
               parallel_preassembly?:PreassemblyTask[]|null,dual_sign?:RouteTask[]|null,test_report?:TestPolicy|null}
RouteTask = {station?:Id|null,capability_id?:Id|null,label?:S(100)|null,responsible?:S(100)|null}
PreassemblyTask = RouteTask & {item_code?:S(100)|null,revision?:S(80)|null,quantity?:Count|null,
                               requires_quality?:boolean,bom_mode?:"module"|"expanded"|null}
DispositionRule = {mode:"quality_review"|"direct_retest"|"rework_retest",target_step_id?:KeyId|null}
TestPolicy = {mode:"device"|"manual",min_reports?:Id,
              measurements?:{id:S(100),unit?:S(30)|null,min?:number|null,max?:number|null}[]}
Graph = {version:1,edges:{from:KeyId,to:KeyId}[],positions?:Record<KeyId,{x:number,y:number}>,
         options?:{id:KeyId,label?:string|null,values?:{id:KeyId,label?:string|null}[],selected?:KeyId|null}[],
         conditions?:{step_id:KeyId,option:KeyId,equals:KeyId}[]}
RouteBom = {key:KeyId,step_id:KeyId} for ERP, {id:Id,revision?:S(80)|null,qty:Qty+,step_id:KeyId} for trial
FrozenRoute = {title:string,notes:string|null,line_id:Id,source:"erp"|"trial",source_ref:string,
               steps:FrozenStep[],bom:FrozenBom[],direct_bom:FrozenBom[],fqc:string[],graph:Graph|null}
FrozenStep = {id:KeyId,number:Id,name:string,depends_on:KeyId[],station_id:Id|null,capability_id:Id|null,
              craft_id:Id|null,responsible:string,class:string,ipqc_every:Count,critical:boolean,timed:boolean,
              checks:string[],test:boolean,test_report:TestPolicy|null,quality_disposition:DispositionRule|null,
              actions:{id:KeyId,action_version_id:Id,kind:ActionKind,name:string,parameters:ActionParameters,
                       depends_on:KeyId[],parallel_preassembly:PreassemblyTask[],dual_sign:RouteTask[]}[]}
FrozenBom = {id:Id,code:string,revision:string|null,qty:Qty+,step:Id}
```

Material, category and unit alias reads require `execution.engineer`, `execution.quality` or `tab:materials`. Writes require `execution.engineer` or `tab:materials`. All three lists search code and name or, for aliases, alias and standard unit. Foreign write targets return 404. Tenants can reference shared categories marked `read_only:true`. Only the owning scope may change or delete a category.

Creating a material defaults a missing or null unit to `pcs`. Updates accept a nonempty unit when supplied. A null `material_type_id` clears the category. The default scrap percentage accepts 0–100 with up to two fractional digits. List and create responses return a number, while edit and toggle responses use a two-place decimal string. Each toggle reverses the current state. Deletion returns 422 for a BOM reference or positive available lot quantity. Soft deletion frees the material code for reuse in the same scope.

Category deletion is permanent and returns 422 if any material or inspection plan still references it, including records in the trash. Alias and unit values begin with a letter or digit. Normalized aliases are unique within the tenant. The unit suggestions combine distinct units from aliases, materials and products in that scope. [Material controller](../backend/app/Http/Controllers/Api/Mes/Engineering/MaterialMasterController.php) · [Material validation](../backend/app/Http/Requests/Api/Mes/Engineering/MaterialMasterRequest.php)

Drafts permit incomplete fields. Validation returns `valid:false` for a well-formed draft that fails compilation, and 422 for an invalid request shape. At most 60 steps, 24 actions per step, 500 BOM assignments, 30 FQC checks, 240 edges, 12 graph options, 1 parallel preassembly task and 2 dual-sign tasks per action. Graph dependencies must be acyclic, option references must resolve, and active graph variants must satisfy station and quality rules. ERP BOM rows assign snapshot keys to steps. Trial BOMs use an independent product revision with no published ERP BOM and explicit material/quantity rows. Base BOM spreadsheets have headers `material_code,component_product_code,step_number,quantity_per_unit,per,scrap_percentage,consumed_at,sort_order,notes`. Require exactly one component code and the quantity. Default `per` to `unit`, keep four fractional digits of native BOM precision and use 0–100 for scrap percentage. Identify upserts by component kind and code within the template, reject duplicates and apply the complete valid preview atomically. Changes since the preview give `STALE_PREVIEW`. Revision codes match `^[A-Za-z0-9.-]+$` and a linked template has the same parent product. [Native BOM model](../backend/app/Models/BomItem.php) · [BOM import](../backend/app/Services/Erp/BomImportService.php) · [Spreadsheet reader](../backend/app/Services/Import/SpreadsheetReader.php) · [Route input rules](../backend/app/Services/Execution/RouteDesignInput.php)

The route designer queues distinct snapshots for `PUT /api/mes/v1/engineering/routes/{revision}/draft`. This alias also returns `inspection:RouteInspection`. It waits for a matching `request_id` and `previous_token` before sending the next snapshot with `save.token`. A failed save stops the queue. Only the acknowledged snapshot becomes the saved baseline, so later edits stay dirty.

There is one version-0 draft per revision. Compare the ULID under lock before comparing the design. An identical save with the current ULID retains it. A changed save rotates it. Persist the `save` receipt in that transaction, scoped to tenant, revision and actor, and return the exact committed pair even if a later edit commits before the response arrives. A save using an old token gives `STALE_DRAFT` even if the submitted body now matches. Use a fresh `request_id` for every distinct edit submitted. After an uncertain save, recover the receipt through the read endpoint and reload the current draft before retrying. Use the existing compiler's SHA-256 of normalized compiled quality conditions for inspection, approval and publish. Include the new inspection policy and serial binding rules when they affect the approved operation. Layout-only positions are excluded. Approval is bound to the reviewed fingerprint and the semantic editor must differ from the reviewer. Reuse a prior approval only when the compiler and service deem it valid for the same conditions. Publish freezes the next version and leaves released orders on their existing snapshot. [Draft state and approval](../backend/app/Services/Execution/RouteDesignService.php) · [Route compiler](../backend/app/Services/Execution/RouteCompiler.php) · [Standard action versions](../backend/app/Services/Execution/StandardActions.php)

For newly structured action parameters, canonicalize nested objects by sorting keys recursively and keep arrays ordered. Use validated JSON numbers, booleans and strings, with absent optional keys omitted. Include field IDs, types, validation limits, pass values, photo and signature policy, and SN restrictions in the fingerprint's quality conditions where the action gates a quality-controlled result. Recompute during approval and publish within the draft lock. A changed hash with the current token yields `STALE_FINGERPRINT`. An approval granted by the publisher for that same draft cannot authorize publishing.

## Planning

| Method | Path relative to `/api/mes/v1/planning` | Request | Response data |
| --- | --- | --- | --- |
| GET | `/work-orders` | `List & {status?:OrderStatus,line_id?:Id,revision_id?:Id,sales_line_id?:Id}` | `Page<Order>` |
| GET | `/orders` | `List & {status?:OrderStatus,line_id?:Id,revision_id?:Id,sales_line_id?:Id}` | `Page<Order>` |
| POST | `/orders` | `PlanInput` | `{group_id:Id,orders:Order[],warning:string\|null,voucher_ids:Id[],vouchers:Voucher[]}` · 201 on creation, 200 on replay |
| PATCH | `/orders/{workOrder}/erp-binding` | `ErpBinding` | `Order` |
| GET | `/work-orders/{id}` | — | `OrderDetail` |
| GET | `/release-options` | — | `{lines:Line[],revisions:{id:Id,line_ids:Id[],label:string}[]}` |
| POST | `/work-orders/release` | `ReleaseInput` | `{group_id:Id,orders:Order[],warning:string\|null,voucher_ids:Id[]}` · 201 on creation, 200 on replay |
| GET | `/erp-sales-lines` | `{order_no:S(80),revision_id?:Id}` | `{id:Id,order_no:string,line_no:string,revision_id:Id,remaining:Count}[]` |
| POST | `/work-orders/{id}/adjust-unlaunched` | `{request_key:S(64),reason:S(1500)} & ({new_target:Count,cancel_remaining?:false}\|{cancel_remaining:true})` | `{order:Order,previous_target:Count,new_target:Count,removed_qty:Count,request_key:string,voucher_ids:Id[]}` |

```text
OrderStatus = "PENDING"|"ACCEPTED"|"IN_PROGRESS"|"BLOCKED"|"PAUSED"|"CHANGE_HOLD"|"DONE"|"REJECTED"|"CANCELLED"
Order = {id:Id,order_no:string,status:OrderStatus,revision_id:Id|null,product:CodeRef,line_id:Id|null,
         erp_project_no:string|null,erp_job_nos:string[],
         release_id:Id|null,route_version:Id|null,group_id:Id|null,sales_line_id:Id|null,sales_order:string|null,
         planned_qty:Count,launched_qty:Count,unlaunched_qty:Count,completed_qty:Count,due_date:Date|null,
         launch_capacity:Count,can_batch_launch:boolean,can_print_labels:boolean}
OrderDetail = Order & {batches:{id:Id,lot_number:string,target_qty:Count,status:string}[],
                       voucher_ids:Id[],allowed_actions:("adjust_unlaunched"|"view_traveler")[]}
ReleaseInput = {order_no:S(100),revision_id:Id,sales_order?:S(80)|null,sales_line_id?:Id|null} &
               ({line_id:Id,quantity:Id} | {splits:{line_id:Id,quantity:Id}[]})
ErpBinding = {erp_project_no?:S(100)|null,erp_job_nos?:S(100)[]|null}
PlanInput = {plan_ref:S(100),revision_id:Id,sales_order?:S(80)|null,sales_line_id?:Id|null,
             planned_start_at?:Time|null,erp_project_no?:S(100)|null} &
            ({line_id:Id,quantity:Id,erp_job_nos?:S(100)[]} | {splits:{line_id:Id,quantity:Id,erp_job_nos?:S(100)[]}[]})
```

`POST /api/mes/v1/planning/orders` accepts `order_no` as an alias for `plan_ref`. If both are present they must match. The optional ERP project covers all splits. Top-level `erp_job_nos` and `splits` are mutually exclusive. Sending a non-empty job list at the top level with `splits` returns 422. For split plans, send each line's jobs in `splits.*.erp_job_nos`. Supply at most 200 jobs per order. Trim and deduplicate jobs in first-seen order. Within one tenant, a job cannot belong to multiple non-cancelled orders. Job count may differ from planned quantity. Include the original binding when replaying the plan.

`PATCH /api/mes/v1/planning/orders/{workOrder}/erp-binding` requires `edit work orders` and access to the order. Cancelled orders reject edits. Omitted fields retain their values. Pass `null` to clear the project or `[]` to clear the jobs. A supplied array replaces the whole list. Planning and voucher list searches accept ERP project and job numbers in `q`. The traveler returns the binding in `order`, and the voucher detail returns it in `work_order`.

Use `launch_capacity` to determine how many units can be generated. It includes authorized replacements for scrapped units. The two capability flags reflect the caller's batch label permission, and `can_batch_launch` also requires an accepted or in-progress order.

Release requires `create work orders` and the work-order create policy. Each split is a distinct available line compatible with the selected released revision. Quantity is 1–999999 per line. Use the plan reference within tenant as the replay key for the normalized revision, sales line and splits. Create and lock one order per line atomically, sorting lines by ID before assigning suffixes `-01`, `-02`, and so on. A sales line must match the revision and active ERP snapshot. Preserve the service warning for quantities above ERP sales-line remainder. Order release creates the matching `auto_on_release` vouchers in the same transaction, one per order and source warehouse with material demand. Decreasing the plan can trim unissued demand at the same time. Issued and signed stock follows the return workflow. `new_target` must be below the current target and at least the launched quantity. Cancellation sets the target to the launched quantity and retains all launched unit records. The page exposes explicit release, line splits and plan adjustment. It has no auto-scheduling UI. [Work-order planning](../backend/app/Services/Execution/WorkOrderPlanService.php) · [Release snapshots](../backend/app/Services/Execution/ReleaseService.php) · [Existing sales lookup](../backend/app/Http/Controllers/Web/Operator/ExecutionController.php)

## Warehouse

### Purchase intake and opening stock

| Method | Path relative to `/api/mes/v1/warehouse` | Request | Response data |
| --- | --- | --- | --- |
| GET | `/deliveries` | `List & {supplier_code?:S(80),delivery_no?:S(80),lot_code?:S(100)}` | `Page<Receipt>` |
| GET | `/deliveries/lookup` | `{supplier_code:S(80),delivery_no:S(80)}` | `{header:DeliveryHeader,rows:DeliveryRow[],recorded:string[],snapshot_at:Time\|null}` |
| GET | `/purchase-lines` | `{supplier_code:S(80),order_no:S(80),material_code:S(100)}` | `PurchaseLine[]` |
| POST | `/deliveries/stage` | `{header:DeliveryHeader,rows:DeliveryRow[]}` | `{token:Token,expires_at:Time,header:DeliveryHeader,rows:StagedDeliveryRow[],can_commit:boolean}` |
| POST | `/deliveries/commit` | `Key`, `{token:Token}` | `{header:DeliveryHeader,receipts:Receipt[]}` · 201 on creation, 200 for existing identical delivery |
| GET | `/receipts/{id}/label` | — | `application/pdf` |
| POST | `/receipts/{id}/putaway` | `Key`, `{lot_code:S(100),location_code:S(100),serials?:S(100)[],serials_by_lot?:S(100)[][]}` | `{receipt:Receipt,stock_document:StockDoc}` |
| GET | `/opening-stock` | `List & {state?:OpeningState,reference?:S(100)}` | `Page<OpeningCount>` |
| POST | `/opening-stock/preview` | `OpeningInput` | `{token:Token,expires_at:Time,normalized:OpeningInput,material:CodeRef\|null,location:Bin\|null,warehouse:string\|null}` |
| POST | `/opening-stock/confirm` | `Key`, `{token:Token}` | `OpeningCount` · 201 on creation, 200 for review or an existing identical count |

```text
DeliveryHeader = {supplier_code:S(80),delivery_no:S(80),delivery_date?:Date|null}
DeliveryRow = {delivery_line_no:S(40),organization_code?:S(40)|null,order_no:S(80),purchase_line_no?:S(40)|null,
               material_code:S(100),material_revision?:S(80)|null,expected_qty:Qty+,received_qty:Qty,
               supplier_lots?:{reference:S(100),quantity:Qty+}[]}
StagedDeliveryRow = DeliveryRow & {purchase_line_id:Id|null,status:"ready"|"recorded"|"error",
                                  receipt_id:Id|null,errors:Record<string,string[]>}
PurchaseLine = {id:Id,organization_code:string|null,order_no:string,line_no:string,supplier_code:string,
                project_no:string|null,revision:string|null,material:CodeRef,ordered_qty:Qty,
                remaining_qty:Qty,receivable:boolean,closed_at:Time|null,close_reason:string|null,snapshot_at:Time|null}
Receipt = {id:Id,header:DeliveryHeader,row:DeliveryRow,purchase_line_id:Id|null,inspection_id:Id|null,
           received_at:Time,put_away_at:Time|null,stock_document_id:Id|null,label_url:URL|null,
           receiving_state:string,can_put_away:boolean,lot_code:string|null,
           putaway_batches:{reference:string|null,quantity:Qty}[]}
OpeningState = "pending"|"frozen"|"cleared"
OpeningInput = {source_reference:S(100),source_row:S(80),review_id?:Id|null,material_code?:S(100)|null,
                revision?:S(80)|null,no_revision?:boolean,location_code?:S(100)|null,lot_number?:S(100)|null,
                serial_labels?:S(10000)|null,original_label?:S(500)|null,quantity?:Qty|null,
                quality_state:OpeningState,quality_reference?:S(500)|null,notes?:S(500)|null}
OpeningCount = {id:Id,source_reference:string,source_row:string,quality_state:OpeningState,
                initial_count:OpeningInput,review_count:OpeningInput|null,initial_unit:string|null,review_unit:string|null,
                lot_id:Id|null,stock_document_id:Id|null,recorded_by:ActorRef,reviewed_by:ActorRef|null,
                created_at:Time,reviewed_at:Time|null}
```

Keep scanned rows bound to the staged supplier and delivery, with unique delivery line numbers. Supplier lots total the received quantity when entered and may repeat across different rows. A zero receipt has no stock to put away. Preview is read-only and its token binds actor, tenant, normalized rows, snapshot and expiry for 30 minutes. Commit verifies current purchase-line eligibility and locks affected rows before registering all receipts or rolling back all new work. Existing identical rows may be returned on replay. A changed committed row conflicts. Receipt labels are same-origin URLs for printable receipts. Putaway verifies the physical lot and destination scans after applicable clearance. Use `serials` for a single serial-tracked lot or `serials_by_lot` in `putaway_batches` order for splits, with exact approved counts. Putaway posts one receipt document with a line per accepted lot. Opening stock requires material, location, original label, quantity and quality reference for `frozen` or `cleared`. A `pending` count can preserve incomplete evidence. Only a `cleared` count posts usable stock, and clearing requires `inspections.disposition`. Retain initial and review evidence independently. [Receiving controller](../backend/app/Http/Controllers/Web/Operator/PurchaseReceivingController.php) · [Atomic delivery intake](../backend/app/Services/Warehouse/PurchaseDeliveryIntakeService.php) · [Opening stock](../backend/app/Services/Warehouse/OpeningStockService.php)

### Formal material vouchers, inventory and ERP reconciliation

| Method | Path relative to `/api/mes/v1/warehouse` | Request | Response data |
| --- | --- | --- | --- |
| GET | `/vouchers` | `List & {work_order_id?:Id,warehouse_id?:Id,source?:VoucherSource,status?:VoucherStatus}` | `Page<Voucher>` |
| POST | `/vouchers` | `Key`, `VoucherInput` | `Voucher` · 201 |
| GET | `/vouchers/{id}` | — | `Voucher` |
| GET | `/vouchers/{voucher}/prep-list` | `{mode?:"summary"\|"by_job"}` | `PrepList` |
| GET | `/vouchers/{voucher}/prep-list/export` | `{mode?:"summary"\|"by_job",format?:"xlsx"\|"csv"}` | XLSX file or UTF-8 CSV with BOM |
| POST | `/vouchers/{id}/issue` | `Key`, `{reference:S(100),rows:{line_id:Id,lot:S(100),quantity:Qty+,substitute_approval_id?:Id}[]}` | `Voucher` |
| POST | `/vouchers/{id}/receive` | `Key`, `{rows:{transfer_id:Id,lot:S(100),quantity:Qty}[]}` | `Voucher` |
| POST | `/vouchers/{id}/cancel` | `Key`, `{reason:S(1500)}` | `Voucher` |
| GET | `/vouchers/{id}/erp-voucher` | — | `{voucher_id:Id,erp_status:ErpState,documents:StockDoc[]}` |
| GET | `/inventory/raw` | `List & {warehouse_id?:Id,bin_id?:Id,material_id?:Id,status?:LotStatus}` | `Page<RawStock>` |
| GET | `/inventory/finished-goods` | `List & {warehouse_id?:Id,bin_id?:Id,product_id?:Id,serial?:S(100)}` | `Page<FinishedStock>` |
| GET | `/inventory/bins` | `List & {warehouse_id?:Id,is_active?:boolean,purpose?:BinPurpose}` | `Page<Bin>` |
| GET | `/returns` | `List & {voucher_id?:Id,work_order_id?:Id}` | `Page<MaterialReturn>` |
| POST | `/returns` | `Key`, `{voucher_id:Id,transfer_id:Id,lot:S(100),quantity:Qty+,reference:S(100),reason:S(1500)}` | `MaterialReturn` · 201 |
| GET | `/extra-requests` | `List & {work_order_id?:Id,status?:ExtraRequestStatus}` | `Page<ExtraRequest>` |
| POST | `/extra-requests` | `Key`, `{work_order_id:Id,material_id:Id,material_revision?:S(80)\|null,quantity:Qty+,reason:S(1500)}` | `ExtraRequest` · 201 |
| POST | `/extra-requests/{id}/approve` | `Key`, `{side:"engineering"\|"quality"}` | `ExtraRequest` |
| GET | `/substitutes` | `List & {work_order_id:Id,release_id:Id,include_inactive?:boolean}` | `Page<Substitute>` |
| POST | `/substitutes` | `Key`, `SubstituteInput` | `Substitute` · 201 |
| POST | `/substitutes/{id}/quality-confirm` | `Key`, `{quality_reference:S(150)}` | `Substitute` |
| POST | `/substitutes/{id}/revoke` | `Key`, `{reason:S(1500)}` | `Substitute` |
| GET | `/erp-sync/status` | — | `ErpSync` |
| GET | `/stock-documents` | `List & {warehouse_id?:Id,work_order_id?:Id,type?:StockDocType,erp_status?:ErpState}` | `Page<StockDoc>` |
| GET | `/stock-documents/{id}/reconciliation` | — | `Reconciliation` |
| POST | `/stock-documents/{id}/reconcile` | `Key`, `{reason:S(1500)}` | `JobStatus` · 202 |

```text
VoucherSource = "auto_on_release"|"production_request"|"emergency_reissue"
VoucherStatus = "requested"|"picking"|"issued"|"partial_received"|"received"|"discrepancy"|"closed"|"cancelled"
VoucherInput = {work_order_id:Id,release_id:Id,warehouse_id:Id,source:"production_request",reason:S(1500),
                lines:{material_id:Id,revision?:S(80)|null,quantity:Qty+,step?:Id}[]}
Voucher = AuditRef & {id:Id,voucher_no:string,work_order_id:Id,release_id:Id,warehouse_id:Id,source:VoucherSource,
                      status:VoucherStatus,reason:string|null,bad_part_case_id:Id|null,lines:VoucherLine[],
                      issued_by:ActorRef|null,received_by:ActorRef|null,cancelled_at:Time|null,cancel_reason:string|null,
                      erp_status:ErpState,allowed_actions:("issue"|"receive"|"cancel"|"return")[]}
VoucherLine = {id:Id,material:CodeRef,revision:string|null,step:Id|null,requested_qty:Qty,issued_qty:Qty,
               received_qty:Qty,returned_qty:Qty,transfers:Transfer[]}
Transfer = {id:Id,lot_id:Id,lot:string,issued_qty:Qty,received_qty:Qty|null,returned_qty:Qty,returnable_qty:Qty,
            discrepancy_qty:Qty,substitute_approval_id:Id|null,stock_document_id:Id,issued_at:Time,signed_at:Time|null}
LotStatus = "received"|"quarantine"|"released"|"consumed"|"expired"|"rejected"
BinPurpose = "raw"|"finished_goods"|"quarantine"|"preassembly"|"other"
Bin = {id:Id,warehouse_id:Id,code:string,name:string,purpose:BinPurpose,is_active:boolean}
RawStock = {id:Id,material:CodeRef,lot_id:Id|null,lot:string|null,warehouse_id:Id,bin_id:Id|null,
            revision:string|null,unit:string,status:LotStatus|null,on_hand_qty:Qty,available_qty:Qty}
FinishedStock = {id:Id,product:CodeRef,unit_id:Id,serial:string,warehouse_id:Id,bin_id:Id|null,status:string,
                 carton_id:Id|null,pallet_id:Id|null,stock_document_id:Id|null}
MaterialReturn = AuditRef & {id:Id,voucher_id:Id,transfer_id:Id,lot:string,quantity:Qty+,reference:string,
                             reason:string,stock_document_id:Id}
ExtraRequestStatus = "pending"|"approved"|"fulfilled"
ExtraRequest = AuditRef & {id:Id,work_order_id:Id,material_id:Id,material_revision:string|null,quantity:Qty+,reason:string,
                           status:ExtraRequestStatus,engineering_by:ActorRef|null,quality_by:ActorRef|null}
SubstituteInput = {work_order_id:Id,release_id:Id,bom_line:{step:Id,material_id:Id,revision?:S(80)|null},
                   scope:"long"|"order",actual_material_code:S(100),actual_revision?:S(80)|null,
                   primary_quantity:Qty+,actual_quantity:Qty+,valid_from:Date,valid_until?:Date|null,
                   engineering_reference:S(150),requires_quality:boolean,reason:S(1500)}
Substitute = SubstituteInput & {id:Id,status:"pending_quality"|"active"|"revoked"|"expired",
                                quality_reference:string|null,engineering_by:ActorRef,quality_by:ActorRef|null}
ErpState = "pending"|"acknowledged"|"failed"|"not_applicable"
ErpSync = {last_success_at:Time|null,failed_at:Time|null,sources:ErpSource[]}
ErpSource = {source:"purchase"|"bom"|"sales"|"stock",snapshot_at:Time|null,
             condition:"current"|"missing"|"stale"|"unavailable"}
StockDocType = "material_issue"|"material_receipt"|"product_receipt"|"product_issue"
StockDoc = {id:Id,document_no:string,type:StockDocType,status:"draft"|"posted"|"cancelled",
            warehouse_id:Id,work_order_id:Id|null,posted_at:Time|null,erp_reference:string|null,
            erp_synced_at:Time|null,erp_status:ErpState,
            lines:{id:Id,material_id:Id|null,product_type_id:Id|null,material_lot_id:Id|null,quantity:Qty+}[]}
Reconciliation = {document:StockDoc,state:"matched"|"pending"|"mismatch",checked_at:Time|null,
                  mismatches:{line_id:Id|null,field:string,mes_value:string|null,erp_value:string|null}[]}
```

A formal voucher groups material demands and their warehouse handoffs against a released order snapshot. The create endpoint takes `production_request`. Release creates `auto_on_release` vouchers and the quality case creates `emergency_reissue` vouchers. Use separate records for voucher, transfer and posted stock document. Issue checks the requested remainder, eligible lot/bin, approved substitute and availability, then posts the stock document and records the transfer atomically. Receipt records scanned quantities against issued lines and uses an authorized production signer. Warehouse and production receipts are distinct custody events. Material becomes consumable only after confirmed receipt and required quality clearance. Keep shortages visible. A receipt with a lower count records a discrepancy against its transfer. Allow cancellation only before posting stock. Return eligible unused signed quantity through a compensating receipt. Extra requests need separate engineering and quality approval before their demand extends issue capacity. ERP references and timestamps come from the integration acknowledgment. Reconciliation queues a retry/check of the original source document and preserves the ledger and original document number. [Handoff and returns](../backend/app/Services/Execution/MaterialHandoffService.php) · [Substitutes](../backend/app/Services/Execution/SubstituteApprovals.php) · [Stock documents](../backend/app/Services/Warehouse/StockDocumentService.php) · [ERP acknowledgments](../backend/app/Http/Controllers/Api/V1/Erp/StockDocumentExportController.php) · [ERP snapshot health](../backend/app/Services/Execution/ErpSnapshotStatus.php)

Manual issue and cancellation require `receiving.receive`. Receipt requires `execution.material_sign` on the order's line. The signer must differ from any identified issuer. Voucher states include `picking` for partial issue, `issued` for fully issued demand awaiting signatures, `partial_received` for incomplete receipt, `discrepancy` for unresolved shortages, and `received` for fully settled receipt. The independent `erp_sync_status` is one of `pending`, `posted`, `discrepancy`, `not_required`. Preserve `erp_voucher_no` and `erp_notes`. A posted ERP document can still have unsigned transfers.

### ERP preparation and warehouse handoff

`GET /api/mes/v1/warehouse/vouchers/{voucher}/prep-list` and `GET /api/mes/v1/warehouse/vouchers/{voucher}/prep-list/export` share the same tenant and order scope. They accept any of `tab:warehouse`, `warehouse.issue`, `receiving.receive`, `create work orders`, `edit work orders`, `execution.material_sign`. Cancelled vouchers return 409. Both default to `mode=summary`. Export defaults to `format=xlsx` and returns a file directly. Neither endpoint posts stock.

```text
PrepList = {voucher:{id:Id,voucher_no:string,status:VoucherStatus,priority:string,requested_at:Time|null},
            work_order:{id:Id,order_no:string,planned_qty:Count,erp_project_no:string|null,erp_job_nos:string[]},
            mode:"summary"|"by_job",split_applied:boolean,split_notice:string|null,
            summary:{total_items:Count,total_requested:Qty,total_issued:Qty,total_pending_issue:Qty},items:PrepItem[]}
PrepItem = {material_id:Id,material_code:string,material_name:string,material_revision:string|null,uom:string|null,
            supply_mode:string,is_consumable:boolean,step_nos:Id[],qty_requested:Qty,qty_issued:Qty,qty_received:Qty,
            qty_pending_issue:Qty,warehouse_available_qty:Qty,erp_job_no?:string,per_job_qty?:Qty,
            suggested_lots:{lot_number:string,warehouse_code:string,bin_code:string|null,quantity_available:Qty}[]}
```

Aggregate across steps by material identity, revision, unit, supply mode and consumable flag. Pending quantity is `max(0, requested − issued)`. Inventory and suggested lots are advisory. In `by_job` mode, each item gains `erp_job_no` and `per_job_qty` only if the positive job count equals planned units and every requested quantity divides exactly at three decimal places. Otherwise return summary rows with `split_applied=false` and a `split_notice`. Totals always count the original groups. Only the requested amount is apportioned in the export. Never sum repeated issued, pending or available quantities across jobs.

For XLSX and CSV exports with `mode=by_job` and `split_applied=true`, the quantity headers are `每任务应备数`, `整单已发数量` and `整单待备数量`. Summary and fallback rows use `应备总数`, `已发数量` and `待备数量`, with job numbers joined by `、` in `ERP任务号`. In both modes, `供料属性` displays `主材扫码绑定` for `factory_bind`, `工厂领料辅料` for `factory_consumable`, `供应商随件` for `supplier_provided` and `—` for unknown values.

#### ERP dispatch import

`POST /api/v1/erp/material-dispatches/import` is a tenant-scoped integration endpoint with `erp:stock:write`. Send 1–200 rows in `dispatches`. Each row requires `external_reference`, `material_code`, `lot_number`, positive `quantity` with at most three decimal places, and at least one of `work_order_no` or `erp_job_no`. Send consistent identifiers when supplying both. Optional fields include `erp_project_no`, `erp_transaction_id`, `erp_voucher_no`, `material_revision`, `supplier_lot_no`, `warehouse_code`, `unit_of_measure`, `issued_at` and `notes`. Specify the revision when several match. See the [operator guide and sample request](erp-warehouse-handoff-guide.md).

Request validation failures return 422. Valid requests process rows in separate transactions and return `{data:{imported,skipped,errors,results}}` with HTTP 200 or 207 when any row fails. Inspect each result by one-based `row` and `external_reference`. Reuse the same external reference for retries on the same order. Matching material, lot and quantity replay as `skipped` with the existing transfer IDs. Conflicting values produce a row error.

When the service cannot match a unique work order, both `data.errors` and `data.results` include `{"error_code":"UNMATCHED_WORK_ORDER","work_order_id":null}` alongside `row`, `external_reference` and `message`. The corresponding result also has `"status":"error"`. Check the order number and ERP job binding before retrying that row.

For accepted issues the service checks frozen BOM capacity and lot eligibility, allocates across matching voucher lines and posts stock document lines with `booked_at_source = true`. ERP has already booked the movement, so MES records custody without a second inventory deduction. The transaction sets `erp_synced_at` before commit to exclude the documents from pending ERP export. Transfers carry `issued_source = 'erp'`, `issued_by = null`, `erp_job_no`, `erp_project_no` and `erp_transaction_id`. Unsigned batches enter the fixed station's `GET /station-terminal/material-sign/queue`. The signer uses `POST /station-terminal/material-sign/scan` with `quick` or `verify` mode. Resolve ambiguous lots by transfer ID. A short receipt requires a discrepancy reason.

## Execution and fixed terminal

### Traveler and preassembly

| Method | Path relative to `/api/mes/v1` | Request | Response data |
| --- | --- | --- | --- |
| GET | `/orders/{id}/traveler` | `{unit?:Id,step?:Id,station_id?:Id,tab?:TravelerTab}` · `step` requires `unit` | `Traveler` |
| GET | `/orders/{id}/traveler/reference` | — | `image/png` |
| POST | `/orders/{workOrder}/units/batch-launch` | `{quantity:Count,station_id?:Id\|null,serials?:S(128)[],request_key?:UUID\|null}` · optional `Idempotency-Key` UUID | `BatchLaunch` · 201 |
| GET | `/orders/{workOrder}/labels/{format}` | `format=pdf\|zpl`, `{unit_ids?:string,scope?:"all"\|"unconfirmed"}` | `application/pdf` inline or `application/zpl` attachment |
| POST | `/orders/{workOrder}/preparations` | `{release_id:Id,action_id:S(48),station_id:Id}` | `{preparations:Preparation[]}` |
| GET | `/orders/units/{serialUnit}/packaging` | `{station_id?:Id}` | `UnitPackagingState` |
| POST | `/orders/units/{serialUnit}/packaging/cartons` | `{station_id?:Id,code?:string,pallet_id?:Id}` | `{container:Container} & UnitPackagingState` · 201 |
| POST | `/orders/units/{serialUnit}/packaging/pallets` | `{station_id?:Id,code?:string}` | `{container:Container} & UnitPackagingState` · 201 |
| POST | `/orders/units/{serialUnit}/packaging/pack` | `{station_id?:Id,carton_id?:Id,pallet_id?:Id}` | `UnitPackagingState` |
| POST | `/orders/units/{serialUnit}/packaging/cartons/{carton}/pallet` | `{station_id?:Id,pallet_id:Id}` | `UnitPackagingState` |
| POST | `/orders/units/{serialUnit}/packaging/cartons/{carton}/close` | `{station_id?:Id}` | `UnitPackagingState` |
| POST | `/orders/units/{serialUnit}/packaging/pallets/{pallet}/close` | `{station_id?:Id}` | `UnitPackagingState` |
| GET | `/preassembly/batches` | `List & {status?:PreassemblyState,revision_id?:Id}` | `Page<PreassemblyBatch>` |
| GET | `/preassembly/batches/{id}` | — | `PreassemblyBatch & {parts:PreassemblyPart[],reservations:PreassemblyReservation[]}` |
| GET | `/preassembly/catalog` | `{target_order?:Id}` | `{options:{option:Sha256,revision_id:Id,station_id:Id,item:string,revision:string}[],locations:Bin[],demands:PreassemblyDemand[]}` |
| POST | `/preassembly/batches` | `{request_id:UUID,quantity:Id,location:Id} & (PreassemblyTarget\|{option:Sha256})` | `PreassemblyBatch` · 201 on creation, 200 on replay |
| POST | `/preassembly/batches/{id}/receive` | `Key`, `{serial:S(100)}` | `{batch:PreassemblyBatch,part:PreassemblyPart}` |
| POST | `/preassembly/batches/{id}/inspect` | `Key`, `{passed:boolean,note:S(1500)}` | `PreassemblyBatch` |
| POST | `/preassembly/allocations` | `{batch:Id,request_id:UUID,quantity:Id,reason:S(1500),from?:Id} & (PreassemblyTarget\|{from:Id})` | `{batch:PreassemblyBatch,reservations:PreassemblyReservation[]}` |
| POST | `/preassembly/bindings/{id}/detach` | `Key`, `{serial:S(100),code:S(32),station:Id,reason:S(1000)}` | `{binding_id:Id,detached_at:Time,part:PreassemblyPart}` |
| GET | `/preassembly/labels/{code}` | — | `image/svg+xml` |

```text
TravelerTab = "steps"|"materials"|"inspection"|"tests"|"rework"|"packing"
UnitStatus = "in_production"|"completed"|"scrapped"|"shipped"|"blocked"
Unit = {id:Id,order_id:Id,psn:string|null,sn:string|null,status:UnitStatus}
TravelerUnit = Unit & {label_confirmed:boolean|null}
BatchLaunch = {order_id:Id,count:Count,units:Unit[],unit_ids:Id[],launch_capacity:Count,
               label_pdf_url:URL,label_zpl_url:URL}
Preparation = {id:S(48),name:string,text:string,step:FrozenStep,current:boolean,
               person:string|null,workstation:string|null,performed_at:Time|null}
Traveler = {order:Order,unit:TravelerUnit|null,tab:TravelerTab,route:FrozenRoute,reference_url:URL|null,
            units:TravelerUnit[],launch_capacity:Count,requires_label:boolean,preparations:Preparation[],
            can_batch_launch:boolean,can_print_labels:boolean,has_label_template:boolean,
            steps:StepProgress[],materials:GenealogyNode[],inspections:SheetRecord[],
            tests:TestRun[],reworks:Rework[],packing:PackingList|null,holds:Hold[]}
StepProgress = {number:Id,cycle:Id,release:Id,station_id:Id|null,station_choices:Id[],
                state:"waiting"|"ready"|"active"|"completed"|"held",blockers:string[],actions:ActionProgress[]}
PreassemblyState = "open"|"inspection"|"released"|"rejected"
PreassemblyBatch = {id:Id,code:string,work_order_id:Id,revision_id:Id,item:string,revision:string,location:Id,
                    status:PreassemblyState,quantity:Count,received:Count,available:Count}
PreassemblyPart = {id:Id,code:string,source_unit:Unit,recorded_at:Time,bound_at:Time|null,detached_at:Time|null,label_url:URL}
PreassemblyTarget = {target_order:Id,release:Id,step:Id,feeder:S(48)}
PreassemblyDemand = PreassemblyTarget & {revision_id:Id,station_id:Id,quantity:Count,requires_quality:boolean}
PreassemblyReservation = PreassemblyTarget & {id:Id,batch_id:Id,quantity:Count}
```

An explicit unit outside the selected order returns 404. Use the selected unit's pinned release for route, BOM and cycle. Without a unit the traveler is order-scoped. `tab` defaults to `steps`. A traveler unit's `label_confirmed` is `null` if it has no initial label record.

Batch generation and printing require production operation, supervision, or work-order planning permission and access to the order's tenant and line. Generate 1–500 units atomically within `launch_capacity`. Supply a list containing exactly `quantity` unique normalized identifiers or use the configured sequence. Label-first routes issue final SNs. Other routes issue process codes. The initial label binds to the supplied candidate station, or to the eligible station that first scan-confirms it. Retry the same request with the same UUID to recover the original 201 response. Batch generation can proceed while materials are being issued. Shop-floor confirmation and start enforce the frozen route's material and preparation gates.

Label downloads accept a comma-separated list of unit IDs from the order. Without an explicit list, `all` selects non-terminal units and `unconfirmed` selects those with an initial label awaiting confirmation. Unknown or out-of-order IDs return 404. An explicit list containing completed, shipped, or scrapped units returns 422. Each download accepts up to 200 labels and uses the tenant's default serial-unit template with barcode or QR. Successful downloads use `Cache-Control: private, no-store`. The generated download URLs target the units created by that request. Split larger selections into groups of at most 200.

Complete preparations in locked route order at the supplied qualified station. Use the order's current `release_id` and the preparation's `id` as `action_id`. The response returns the current preparation checklist. [Execution traveler API](../backend/app/Http/Controllers/Api/Mes/Execution/OrderTravelerController.php)

Keep preassembly quantity within 1–9999, and preserve tenant-scoped create and batch-scoped allocation UUID replay semantics. `from` identifies the existing reservation to reduce or move. Installation requires a matching released part and target release/step/feeder. Detachment preserves the old edge and places the part into disposition. [Preassembly controller](../backend/app/Http/Controllers/Web/PreassemblyController.php) · [Preassembly inventory](../backend/app/Services/Execution/PreassemblyInventory.php)

### Terminal session and scan transport

`/mes/terminal` calls `/station-terminal/*` with the same-origin binding cookie, web CSRF on writes and `X-Station-Session` for worker commands. A new worker/login revision or expired worker session invalidates outstanding work. Pairing binds the device to a station for 90 days. Badge sessions have a 30-minute idle lifetime with the existing activity refresh. The personal web session and the badge worker remain distinct. Use `X-Mes-Contract: 1` on the existing JSON URLs in this table to request the v2 envelope and projection. Existing clients without this header keep their native response format. New JSON URLs use the v2 format by default. The legacy `/station-terminal` page keeps its existing SPA-independent transport. [Station routes](../backend/routes/station-terminal.php) · [Work routes](../backend/routes/station-terminal-work.php) · [Badge guard](../backend/app/Http/Middleware/AuthenticateStationBadge.php) · [Badge service](../backend/app/Services/Execution/StationBadgeAccess.php)

| Method | Path relative to `/station-terminal` | Request | Response data |
| --- | --- | --- | --- |
| GET | `/session` | — | `TerminalSession` |
| POST | `/badge` | `{code:ScanCode,intent:"auto"\|"enter"\|"leave",revision:Count}` | `TerminalSession` |
| GET | `/work` | `{unit?:Id,step?:Id,cycle?:Id,release?:Id}` · all four when focusing a step | `TerminalDesk` |
| POST | `/scan` | `ScanInput` · code limit 128 | `TerminalReceipt` |
| POST | `/smart-scan` | `ScanInput & {intent?:ScanIntent,badge_revision?:Count}` · code limit 128 | `ScanResult` |
| POST | `/action` | `TerminalAction` | `TerminalReceipt` for work, `Challenge` for `fqc_prepare` |
| GET | `/label/{unit}` | — | `application/pdf` |
| GET | `/sop-media/{media}` | `{order:Id,step:Id,unit?:Id\|null,thumb?:boolean}` | Authorized SOP image. Append `thumb=1` to the supplied URL for a thumbnail. |

```text
TerminalSession = {station:{id:Id,code:string,name:string,line_id:Id,line_name:string|null}|null,
                   terminal:TerminalDevice|null,
                   worker:{id:Id,user_id:Id,name:string,session_id:Token,expires_at:Time}|null,
                   revision:Count|null,personal_login:boolean}
Focus = {unit:Id,step:Id,cycle:Id,release:Id}
ScanCode = S(128), excluding Unicode category C control/format characters
ScanInput = {operation:UUID,code:ScanCode,focus?:Focus,selection?:{step:Id,cycle:Id,release:Id}}
ScanIntent = "auto"|"badge"|"unit"|"material"|"preassembly"|"bin"|"carton"|"pallet"|"final_sn"
ScanResult = {kind:"badge",session:TerminalSession} | {kind:"work",receipt:TerminalReceipt}
TerminalDesk = {job:TerminalJob|null,waiting:string|null,queue:[]}
TerminalJob = {order_id:Id,order_no:string,release:Id,step:Id,step_name:string,product:string|null,sop:string|null,
               unit:Id|null,serial:string|null,cycle:Id|null,waiting:string|null,active:boolean,mine:boolean,
               finish_requested:boolean,presented:boolean,mode:"preparation"|"issue_label"|"launch_process"|
                 "preparation_required"|"confirm_label"|"start"|"work"|"fqc"|"choose",
               preparation?:S(48)|PendingPreparation,text?:string,
               can_fqc?:boolean,needs_fqc?:boolean,fqc_status?:"waiting"|"pending"|"released",checks?:string[],
               sop_media?:{id:Id,caption:string|null,url:URL}[],actions:ActionProgress[],next:NextAction|null,choices:StepChoice[]}
ActionProgress = {id:KeyId,kind:ActionKind,name:string,state:"waiting"|"ready"|"done"|"held",
                  parameters:ActionParameters,recorded:boolean,pending_signers:string[]}
NextAction = {kind:"manual"|"timed"|"material"|"stock_feeders"|"test"|"ipqc"|"wait"|"legacy_feeders"|
                   "legacy_manual"|"store"|"finish"|"sign"|"inspection_sheet"|"bind_final_sn"|"pack",
              name:string,action_id:KeyId|null,parameters:ActionParameters|null,blockers:string[],
              fields?:{key:string,label:string}[],checks?:string[],
              can_mutual?:boolean,can_ipqc?:boolean,can_supervisor_sign?:boolean,
              needs_ipqc?:boolean,needs_supervisor_sign?:boolean,
              materials?:{material:CodeRef,revision:string|null,required:Qty,installed:Qty,invalid:boolean}[],
              feeders?:{key:S(48),label:string,quantity:Count}[],
              test?:{task:UUID|null,started:boolean,can_test:boolean,can_review:boolean,satisfied:boolean,
                     mode:"manual"|"device"|null,reports:TestRun[]}|null,
              sheet?:SheetRecord|null,signer?:{key:string,role:string}}
StepChoice = {step:Id,cycle:Id,step_name:string}
WorkOutcome = "duplicate"|"choose"|"quality"|"signer"|"started"|"pending"|"finish_cancelled"|"quality_signed"|
              "recorded"|"issued"|"material_saved"|"completed"|"serial_bound"|"inspection_held"|"packed"|
              "preparation_required"|"not_ready"
PendingPreparation = {id:S(48),name:string,text:string,step_no:Id,step_name:string,station_allowed:boolean,
                      required_station_names:string[]}
TerminalReceipt = TerminalDesk & {status:WorkOutcome,message:string,unit:Id|null,replayed:boolean,
                                  focus?:{step:Id,cycle:Id,release:Id},choices?:StepChoice[],release?:Id,
                                  order_id?:Id,preparation?:PendingPreparation,continuation_token?:S(4096),
                                  blockers?:string[],operation?:UUID,print_jobs?:PrintJob[]}
```

`GET /work` returns `queue: []`. Without an explicit unit focus it restores the operator's own active unit at this station or returns `job: null`. A completed step returns `job: null`, `waiting: null`, and `queue: []`. Scan the next device or rescan the same device to start its next eligible step. A label scan at an eligible first station can confirm the label and start the step together. An unavailable device scan returns 422 with the relevant route step, station, or blocker when the operator can see the device.

For `GET /station-terminal/sop-media/{media}`, send the current `X-Station-Session` and preserve the order, step and unit query fields from `job.sop_media[].url`. The server verifies access to the released step and the file digest. With `thumb=1`, eligible JPEG, PNG and WebP images larger than 320 pixels on the longest side are scaled proportionally to a 320-pixel PNG. Small images and images that cannot be resized retain their original bytes and media type. Both variants use `private, no-store`. [SOP media](../backend/app/Services/Execution/RouteSopMedia.php)

A physical SN scan can return `status:"preparation_required"` with `job:null`, `order_id`, `release`, `preparation` and a 180-second `continuation_token`. If `preparation.station_allowed` is false, show `preparation.required_station_names`. Otherwise post `kind:"preparation"` to `/action` with the returned order, release, `preparation.id` as `preparation`, and the token. The token binds the terminal, station, worker session, unit, SN, order, release and current preparation. Use the new token for each remaining item. The last confirmation can confirm the label and start work (`started`) or return `recorded` with rescan instructions. Expired or stale continuations require a fresh physical scan.

An early finish scan returns HTTP 200 with `status:"not_ready"` and `blockers:string[]`. It leaves the job active without requesting completion. Show the missing steps and rescan the SN once they are complete. On first start, ordinary instructions without required acknowledgement can be recorded as displayed. Special operations and required acknowledgements retain their manual checks.

`/smart-scan` uses current station and job state to resolve the code. `badge_revision` is required on the badge branch. Active worker branches require `X-Station-Session`. If a code can resolve to different available commands, require an explicit intent or step choice and preserve job focus. A value too long for the selected underlying barcode type yields 422. An `operation` is scoped to the badge revision for session transitions, or to the worker session for work. The server replays committed receipts for identical input. An expired or switched worker token cannot execute an earlier worker's request. Scan ambiguity in parallel operations uses `choices` and `selection`. Focus checks compare all four IDs before any mutation. [Terminal execution](../backend/app/Services/Execution/StationTerminalExecution.php) · [Work selection](../backend/app/Services/Execution/StationTerminalWork.php) · [Existing work receipt](../backend/app/Http/Controllers/Web/Operator/StationTerminalWorkController.php)

`TerminalAction` has `{operation:UUID,kind}` plus exactly the fields shown for that action. For native `/scan` and `/action` calls, flatten `focus:Focus` into `unit`, `step`, `cycle` and `release`. Send a scan selection as `selected_step`, `selected_cycle` and `selected_release`. `Checks` is `{checks:S(200)[]}` with at most 100 distinct entries. `Records` is `{records?:Record<string,S(250)>}` with up to 16 entries. `StockFeeders` is `{stock_feeders:Record<string,S(32)[]>}` with up to 16 keys and 20 scans per key.

| `kind` | Additional fields |
| --- | --- |
| `preparation` | `{order_id:Id,release:Id,preparation:S(48),continuation_token?:S(4096)}` |
| `issue_label`, `launch_process` | `{order_id:Id,release:Id,code?:S(128)\|null}` |
| `material` | `{focus:Focus,code:S(100),quantity:Qty+}` |
| `store` | `{focus:Focus,code:S(100)}` |
| `manual`, `legacy_manual` | `{focus:Focus} & Checks & Records` |
| `legacy_feeders` | `{focus:Focus,feeders:Record<string,S(100)>}` · at most 16 |
| `stock_feeders` | `{focus:Focus} & StockFeeders` |
| `ipqc` | `{focus:Focus,passed:boolean,reason:S(1500)}` |
| `test_match` | `{focus:Focus,run_key:S(120)}` |
| `test_review` | `{focus:Focus,report:Id,reason:S(1500)}` |
| `fqc_prepare` | `{focus:Focus} & Checks` |
| `fqc` | `{focus:Focus} & Checks & Credential` |
| `timed`, `sign`, `test_open`, `test_start`, `continue`, `cancel_finish` | `{focus:Focus}` |

### Secondary signatures on a bound terminal

These endpoints return plain JSON. They leave the primary operator and session expiry unchanged. Send the binding cookie and CSRF token, plus `X-Station-Session` if an operator is present. A bound, unoccupied terminal can omit the session header. The signer must be a different person with line access and the permission for the pending task.

| Method | Path | Request | Response |
| --- | --- | --- | --- |
| POST | `/station-terminal/inline/secondary-sign/identify` | `SecondaryFocus & {kind:SecondaryKind} & SignerIdentity` | `{challenge:Token,methods:SignMethod[],signer_id:Id,signer_name:string,expires_at:Time,checks?:string[]}` |
| POST | `/station-terminal/inline/secondary-sign/execute` | `SecondaryFocus & {challenge:S(4096),operation?:UUID,quality_method:SignMethod,quality_credential:S(512),items?:ReviewItem[],checks?:S(200)[]}` | `{status:"signed",kind:SecondaryKind,unit_id:Id,signer_id:Id,message:string}` |

```text
SecondaryFocus = {unit_id:Id,step?:Id,cycle?:Id,release?:Id,action_id?:S(48)}
SecondaryKind = "ipqc"|"supervisor"|"fqc"
SignerIdentity = {method:"badge",badge_code:ScanCode} | {method:"username",username:S(255)}
SignMethod = "pin"|"password"
ReviewItem = {item_id:KeyId,value:string|integer|boolean,note?:S(2000)|null}
```

- `ipqc` requires `execution.quality` and 1–100 measured items with distinct IDs. Send fractions as decimal strings.
- `supervisor` requires `execution.supervise` and signs the current inspection sheet.
- `fqc` requires `execution.fqc`. The terminal job shows the release checklist while FQC is pending. On both occupied and idle terminals, `identify` returns the required labels in `checks` for FQC and an empty list for other roles. Submit every confirmed label in `execute` (up to 100 distinct labels).

Use one of the returned methods within 120 seconds. Execution rechecks the signer, terminal revision, primary session, badge version when identified by badge, unit focus and inspection digest. A stale or consumed challenge returns 409. For a retry within the valid context, the same `operation` and payload replay the signed receipt. Reusing the UUID with changed input returns 409. [Terminal signatures](../backend/app/Http/Controllers/Api/Mes/Execution/TerminalInlineController.php) · [Signature validation](../backend/app/Services/Execution/UnitQualitySignature.php)

Mutual checking uses `POST /station-terminal/inline/inspection/sign/challenge` followed by `POST /station-terminal/inline/inspection/sign` with `role:"mutual"`, `badge_code`, `quality_challenge`, `quality_method` and `quality_credential`. Both calls include `unit_id`, `step`, `cycle`, `release`, `action_id`, `role` and `badge_code`. A badge-only worker with a configured signing PIN can choose `pin`. Password verification requires workbench login. Reissuing the badge invalidates the challenge.

For steps with `min_operators >= 2`, the qualified crew must be present before manual work records, self-inspection entries and completion. Critical steps, special steps and inspections requiring supervisor sign-off also require a qualified second person checked in as `guardian`. [Crew checks](../backend/app/Services/Execution/StepCrew.php)

### Structured inspection, mobile capture and serial conversion

| Method | Path relative to `/station-terminal` | Request | Response data |
| --- | --- | --- | --- |
| POST | `/inspection-sheets/record` | `{operation:UUID,focus:Focus,action_id:KeyId,version?:Count,values:Record<KeyId,number\|boolean\|string>,note?:S(1500)}` | `SheetRecord` · 201 on creation |
| POST | `/inspection-sheets/{id}/photos` | multipart `{operation:UUID,version:Count,field_id?:KeyId,file:File}` | `{record:SheetRecord,photo:SheetPhoto}` · 201 |
| GET | `/inspection-sheets/{id}/photos/{photo}` | — | stored image media type |
| POST | `/inspection-sheets/{id}/mobile-token` | `{operation:UUID,version:Count,field_id?:KeyId}` | `{url:URL,expires_at:Time}` · 201 |
| POST | `/inspection-sheets/{id}/challenge` | `{focus:Focus,version:Count,role:"self"\|"mutual",signer_badge?:ScanCode}` | `Challenge` |
| POST | `/inspection-sheets/{id}/sign` | `{operation:UUID,focus:Focus,version:Count,role:"self"\|"mutual",signer_badge?:ScanCode,credential?:Credential}` | `{record:SheetRecord,receipt:TerminalReceipt}` |
| POST | `/inspection-sheets/{id}/ng-hold` | `{operation:UUID,focus:Focus,version:Count,reason:S(1500)}` | `{record:SheetRecord,hold:Hold,receipt:TerminalReceipt}` |
| POST | `/bind-final-sn` | `{operation:UUID,focus:Focus,action_id:KeyId,code:S(100),psn?:S(100)}` | `{unit:Unit,old_psn:string,sn:string,receipt:TerminalReceipt}` |

| Method | Path relative to `/api/mes/v1/mobile-photo` | Request | Response data |
| --- | --- | --- | --- |
| GET | `/` | `Authorization: MesPhoto <token>` | `{field_label:string\|null,expires_at:Time,max_bytes:Count,media_types:string[]}` |
| POST | `/` | `Authorization: MesPhoto <token>`, multipart `{upload_id:UUID,file:File}` | `{photo_id:Id,uploaded_at:Time}` · 201 on creation, 200 on replay |

```text
SheetPhoto = Evidence & {field_id:KeyId|null}
SheetRecord = {id:Id,focus:Focus,action_id:KeyId,action_version_id:Id,version:Count,definition:InspectionSheet,
               values:Record<KeyId,number|boolean|string>,note:string|null,result:"ok"|"ng",
               status:"recorded"|"awaiting_signatures"|"signed"|"held",photos:SheetPhoto[],signatures:Signature[],
               hold_id:Id|null,recorded_by:ActorRef,recorded_at:Time}
```

The first record creates a sheet for the action and cycle. Edits compare `version` under lock and increment it, as do uploads and signatures. Bind the frozen schema and all evidence to the same unit, release, step and cycle. Evaluate verdict on the server. `ng` immediately creates a blocking unit hold in the record transaction and returns its ID. `ng-hold` confirms the same hold with the operator's reason and remains idempotent per sheet. Editing cannot clear that hold. Required photos and signatures gate action completion. Sheet edits and evidence attachments stop once signatures start, preserving exactly what was signed. Verify the configured signer roles and craft against live qualified users. Mutual signature requires a second user identified by badge and requires their credential if `mutual_reauth` is set. A mutual badge identifies the signer without changing the terminal's worker session. Bind challenges to signer, station session, sheet version, role and normalized payload for 120 seconds.

Mobile grants authorize only metadata for one intended photo and its upload. Read the token once from the share URL fragment and clear the fragment from browser history. Use the dedicated header with `credentials: 'omit'`. This endpoint accepts the scoped upload grant in place of web session and CSRF, and ignores ambient cookies. Bind grants to tenant, originating actor and worker session, sheet ID and exact version, optional field, and a five-minute expiry. One successful upload consumes the grant. Replays of the same `upload_id` and file return the original receipt within the grant expiry. Reject changed content or stale versions, and recheck grant expiry and revocation before acceptance. Accept JPEG, PNG and WebP images up to 8 MiB, validate decoded content, strip metadata and store privately. Grant metadata and receipt contain no unit details and provide no evidence download capability. The station refreshes its current job after the upload. Reuse image sanitization and controlled evidence access. [Image sanitization](../backend/app/Services/Media/ImageSanitizer.php) · [Quality signatures](../backend/app/Services/Execution/UnitQualitySignature.php)

`bind_final_sn` changes the current physical identifier for the same unit mid-route. Resolve the active PSN against the focused unit, require the frozen action to be ready, normalize the scanned final SN through `UnitSerialisation` and lock the unit and identity allocation before applying uniqueness checks. Keep the PSN as a read-only trace alias and retain the same card, genealogy, inspection records and pass history. After binding, station scans that need physical confirmation must use the final SN. Repeat with the same SN returns the existing binding for the same unit. A different or already-owned SN yields 409. Neither initial label issuance nor this action can obtain a new unit by silently replacing focus. [Serial binding and aliases](../backend/app/Services/Traceability/SerialTraceService.php) · [Unit labels](../backend/app/Services/Execution/UnitLabelService.php)

### Inline testing, packing and print queue

For untimed packaging, `/station-terminal/inline/packaging` and its work commands require the operator and terminal session that claimed the step. Another terminal scanning the unit cannot take over an active claim. After closing the required containers, the owner rescans the physical SN to request completion before `POST /station-terminal/inline/packaging/put-away`. Ending the session releases ownership and the finish request. A putaway retry checks the original receipt and posted stock document.

| Method | Path relative to `/station-terminal` | Request | Response data |
| --- | --- | --- | --- |
| POST | `/tests/manual` | multipart `TestInput & {original:File}` · original required, up to 10 MiB | `{test:TestRun,receipt:TerminalReceipt}` · 201 |
| POST | `/tests/report` | multipart `{operation:UUID,focus:Focus,task:UUID,original:File}` · up to 10 MiB | `{test:TestRun,receipt:TerminalReceipt}` · 201 |
| POST | `/packing/cartons` | `{operation:UUID,focus:Focus,code?:S(100)}` | `{container:PackContainer,receipt:TerminalReceipt}` · 201 |
| POST | `/packing/cartons/{id}/pack` | `{operation:UUID,focus:Focus,serial:S(100)}` | `{container:PackContainer,receipt:TerminalReceipt}` |
| POST | `/packing/cartons/{id}/close` | `{operation:UUID,focus:Focus}` | `{container:PackContainer,receipt:TerminalReceipt}` |
| POST | `/packing/pallets` | `{operation:UUID,focus:Focus,code?:S(100)}` | `{container:PackContainer,receipt:TerminalReceipt}` · 201 |
| POST | `/packing/pallets/{id}/pack` | `{operation:UUID,focus:Focus,carton_code:S(100)}` | `{container:PackContainer,receipt:TerminalReceipt}` |
| POST | `/packing/pallets/{id}/close` | `{operation:UUID,focus:Focus}` | `{container:PackContainer,receipt:TerminalReceipt}` |
| POST | `/packing/finished-goods/putaway` | `{operation:UUID,focus:Focus,bin:S(100),container?:{type:"carton"\|"pallet",id:Id}}` | `{stock_document:StockDoc,receipt:TerminalReceipt}` |
| GET | `/print-queue` | `List & {status?:PrintState}` | `Page<PrintJob>` |
| POST | `/print-queue` | `{operation:UUID,focus:Focus,type:PrintType,subject_id:Id,reason?:S(1500)}` | `PrintJob` · 201 |
| POST | `/print-queue/{id}/result` | `{operation:UUID,status:"printed"\|"failed",message?:S(500)}` | `PrintJob` |
| GET | `/print-queue/{id}/document` | — | `application/pdf` |

```text
TestInput = {operation:UUID,focus:Focus,task:UUID,run_key:S(120),verdict:"pass"|"fail"|"rework",
             ended_at:Time,measurements:{id:S(100),value:number,unit?:S(30)|null}[],reason:S(1500)}
TestRun = {id:Id,run_key:string|null,step:Id|null,cycle:Id|null,source:"device"|"manual"|"legacy",
           status:"pending"|"pending_review"|"recorded"|"rejected"|"interrupted",verdict:"pass"|"fail"|"rework"|null,tested_at:Time|null,
           measurements:Measurement[],original:Evidence|null}
Measurement = {id:string,value:number|boolean|string,unit:string|null,min:number|null,max:number|null,pass:boolean|null}
PackContainer = {id:Id,type:"carton"|"pallet",code:string,status:"open"|"closed",units:Unit[],carton_ids:Id[],label_url:URL|null}
PrintType = "unit"|"carton"|"pallet"|"packing_list"
PrintState = "queued"|"printed"|"failed"
PrintJob = {id:Id,type:PrintType,subject_id:Id,status:PrintState,document_url:URL,queued_at:Time,message:string|null}
```

Manual test requires the frozen `manual` policy and an authorized actor. Verify the task against the focused unit, cycle and station, require the configured measurements and original file, and apply report policy limits and discrepancy review before counting a test as accepted. Encode multipart objects and arrays as JSON strings for the named form field and parse them before validation. Packaging checks identity, release, compatibility, quality gates, holds and container state under lock. Carton and pallet close may enqueue a label. Putaway posts finished-goods inventory once through `StockDocumentService`. Print queue status is per station and independent of successful pack/close. Queue and scanner remain available while a print is pending or fails. [Test report controller](../backend/app/Http/Controllers/Web/Operator/TestReportController.php) · [Test policy](../backend/app/Services/Execution/Testing/TestReportPolicy.php) · [Packing](../backend/app/Services/Packaging/UnitPackingService.php) · [Finished goods](../backend/app/Services/Execution/FinishedGoodsService.php)

## Quality and bad-part closed loop

### Tablet process inspection (IPQC)

The quality workbench and `/mes/ipqc` use the personal session cookie. Queue, lookup and detail require `execution.quality` and respect tenant and work-order line visibility. The quality summary also accepts `execution.fqc` and returns zero for `pending_ipqc` without the quality grant.

| Method | Path | Query | Response |
| --- | --- | --- | --- |
| GET | `/api/mes/v1/quality/summary` | — | `data` includes `pending_ipqc`, the count of actionable unit steps across visible lines. |
| GET | `/api/mes/v1/quality/ipqc-queue` | `line_id?,status?,q?,page?,per_page?` | Top-level `data` array, `meta` pagination, `lines` and `counts`. Search by SN, PSN or order number. |
| GET | `/api/mes/v1/quality/ipqc-lookup` | `q` | Exact SN or PSN lookup returns the same detail as the unit endpoint, with the preferred step selected. |
| GET | `/api/mes/v1/quality/ipqc-units/{serialUnit}` | `step?,cycle?` | `data` includes `unit_id,unit,order,release,step,steps,active_step`. An unknown step gives 404 and a supplied stale cycle gives 409. |
| GET | `/api/mes/v1/orders/{workOrder}/sop-media/{media}` | `unit_id?,thumb?` | Order viewers and scoped users with `execution.quality` may read authorized release media. Keep `unit_id` to pin the unit release. Use `thumb=1` for the thumbnail and omit it for the original. |

The default `status=actionable` combines `ready` and `ng`. Those filters map to `queue_state` and count keys `ready_for_ipqc` and `ipqc_ng` respectively. Other filters are `waiting_self`, `held` and `all`. Counts apply after line and text filtering and before status filtering and pagination. A row identifies the unit, order, line, `step_no`, station, cycle and operator and includes `reinspection`, `completed_ipqc` and `total_ipqc`. Detail may also show completed or unavailable steps. The selected step supplies `sop.media[].{thumb_url,url}`, hold information and `inspection` with sheets, self values, IPQC values, evidence, signatures and the current gate.

Lookup and detail return `steps[].editable` and `active_step.editable` as booleans. Use the selected step's flag to enable recording, mutual signing and NG holds. Finished production steps, unavailable steps and steps awaiting station assignment are read-only. A held step only permits evidence changes for listed failures when a station is assigned. If the flag is absent, treat `held`, `unavailable` and `completed` as read-only for review and signing.

All writes below include `{step,cycle,release,station_id}` from the selected unit step. Send the sheet ID as `action_id` and the item definition ID as `item_id`.

| Method | Path | Additional request fields | Response data |
| --- | --- | --- | --- |
| POST | `/api/mes/v1/orders/units/{serialUnit}/inspection/record` | `{action_id,inspector_role:"ipqc",items:[{item_id,value,note?}]}` | Updated sheet state |
| POST | `/api/mes/v1/orders/units/{serialUnit}/inspection/evidence` | Multipart `action_id,item_id,photo` | `{evidence}` · 201 |
| POST | `/api/mes/v1/orders/units/{serialUnit}/inspection/mobile-token` | `{action_id,item_id}` | `{id,url,upload_url,expires_at,max_uploads}` · 201. Operators and users with `execution.quality` may issue a mobile photo grant under the same station, cycle and failed-item restrictions as direct uploads. |
| DELETE | `/api/mes/v1/orders/units/{serialUnit}/inspection/evidence/{evidence}` | `{action_id?,item_id?,reason:S(1500)}` | `{id,invalidated_at}` |
| GET | `/api/mes/v1/orders/units/{serialUnit}/inspection/evidence/{evidence}` | — | Verified photo bytes for authorized operators, quality staff and supervisors (`execution.supervise`) |
| POST | `/api/mes/v1/orders/units/{serialUnit}/inspection/sign` | `{action_id,role:"mutual",quality_method,quality_credential?}` | Updated sheet state |
| POST | `/api/mes/v1/orders/units/{serialUnit}/inspection/ng-hold` | `{reason?:S(1500)}` | `{hold_id}` for the active inspection hold |

For each `ipqc_verify` item the inspector reviews the operator's read-only value, verdict, recorder and note, then enters an independent value manually. The self-inspection must be recorded first and its recorder cannot verify that item. Submit booleans as JSON booleans and fractional measurements as decimal strings. Notes allow 2,000 characters. Send only edited items, one sheet per request. Refreshes preserve unsaved entries for the same unit, step and cycle.

In addition to the operator workflow, `execution.quality` permits adding and invalidating inspection photos and freezing a unit for a recorded self or IPQC failure. The tablet submits JPEG, PNG or WebP up to 8 MiB. During a hold, evidence changes are restricted to the listed failed items in that cycle. After rework, use the new cycle for retest and clear the hold through the quality workbench.

Mutual signing requires a different person from every self-inspection recorder on the sheet. Resolve missing required values, missing IPQC reviews, missing photos and invalid evidence first. Use `quality_method:"session"` unless `mutual_reauth` requires a personal PIN or password (`pin` or `password` with `quality_credential`). Quality and FQC signers are exempt from routine operator certification checks for mutual signing. Line access, station assignment, signer eligibility and any explicit `mutual_craft` requirement still apply. Operator signers retain their certification checks. [IPQC queue](../backend/app/Services/Execution/IpqcQueueService.php) · [Inspection rules](../backend/app/Services/Execution/ProcessInspectionService.php)

### IQC plans, sampling and disposition

| Method | Path relative to `/api/mes/v1/quality` | Request | Response data |
| --- | --- | --- | --- |
| GET | `/inspections` | `List & {material_id?:Id,lot_number?:S(100),status?:IqcStatus,date_from?:Date,date_to?:Date}` | `Page<Iqc>` |
| POST | `/inspections` | `Key`, `{material_id:Id,lot_number:S(100),quantity_received?:Qty,inspection_plan_id?:Id,supplier_lot_ref?:S(100),source_container_no?:S(100)}` | `Iqc` · 201 |
| GET | `/inspections/{id}` | — | `Iqc` |
| PATCH | `/inspections/{id}/results/{result}` | `{value_numeric?:number,value_boolean?:boolean,value_text?:S(1000),notes?:S(1000)}` · one value matching criterion | `IqcResult` |
| POST | `/inspections/{id}/complete` | `Key`, `{notes?:S(2000)}` | `Iqc` |
| POST | `/inspections/{id}/disposition` | `Key`, `{disposition:IqcDecision,notes?:S(2000)}` | `Iqc` |
| POST | `/inspections/{id}/sampling` | `Key`, multipart `{sampled_qty:Id,defective_qty:Count,defect_category?:S(100),notes?:S(1200),photo?:File}` | `IqcSample` · 201 |
| GET | `/inspections/{id}/sampling/photo` | — | stored image media type |
| GET | `/inspection-plans` | `List & {material_id?:Id,status?:IqcPlanState}` | `Page<IqcPlan>` |
| POST | `/inspection-plans` | `IqcPlanInput` | `IqcPlan` · 201 |
| GET | `/inspection-plans/{id}` | — | `IqcPlan` |
| PATCH | `/inspection-plans/{id}` | `Patch<IqcPlanInput>` | `IqcPlan` |
| POST | `/inspection-plans/{id}/publish` | `Key`, `{}` | `IqcPlan` |
| POST | `/sampling-rules` | `Key`, `SamplingInput` | `SamplingRule` · 201 |

```text
IqcStatus = "pending"|"pass"|"fail"|"conditional_pass"
IqcDecision = "accept"|"accept_with_deviation"|"rework"|"scrap"|"return_to_supplier"|"quarantine"|"reject"
IqcPlanState = "draft"|"published"|"superseded"
CriterionInput = {name:S(150),type:"visual"|"measurement"|"functional"|"pass_fail",
                  required?:boolean,unit?:S(30)|null,spec_min?:number|null,spec_max?:number|null}
IqcPlanInput = {name:S(150),description?:string|null,material_id?:Id|null,material_type_id?:Id|null,
                criteria:CriterionInput[]}
IqcPlan = IqcPlanInput & {id:Id,version:Id,status:IqcPlanState,published_at:Time|null}
IqcResult = {id:Id,criterion:CriterionInput,value_numeric:number|null,value_boolean:boolean|null,
             value_text:string|null,notes:string|null,passed:boolean|null}
Iqc = {id:Id,material:CodeRef,lot_number:string,quantity_received:Qty|null,inspection_plan_id:Id|null,
       plan_version:Id|null,status:IqcStatus,disposition:IqcDecision|"pending",results:IqcResult[],sample:IqcSample|null,
       inspector:ActorRef,started_at:Time,completed_at:Time|null,issue_id:Id|null}
SamplingInput = {plan_id:Id,revision?:S(80)|null,sip_ref:S(120),aql:S(40),
                 bands:{min:Id,max:Id,size:Id,accept:Count,reject:Id}[],photo:boolean}
SamplingRule = SamplingInput & {id:Id,version:Id,published_at:Time}
IqcSample = {inspection_id:Id,sampling_rule_id:Id,sampled_qty:Count,defective_qty:Count,defect_category:string|null,
             verdict:"pass"|"fail",notes:string|null,photo:Evidence|null,recorded_by:ActorRef,recorded_at:Time}
```

`inspections.perform` and inspection policy authorize measurement and completion. `inspections.disposition` authorizes lot disposition. Pin the applicable published plan and sampling rule. Plans may target a material, a material type, or be generic. Sample bands must satisfy the frozen sample and defect cutoffs, and photos follow the rule and the station image limits. Return a separate inspection status and disposition so completion alone never implies the lot was released. [Inspection API](../backend/app/Http/Controllers/Api/V1/InspectionController.php) · [Plan versions](../backend/app/Services/Quality/InspectionPlanVersionService.php) · [Receiving sampling](../backend/app/Services/Quality/ReceivingSamplingService.php) · [Disposition](../backend/app/Services/Quality/DispositionService.php)

### Route approval, holds and containment

| Method | Path relative to `/api/mes/v1/quality` | Request | Response data |
| --- | --- | --- | --- |
| GET | `/route-approvals` | `List & {line_id?:Id,state?:"pending"\|"approved"}` | `Page<{revision:Revision,token:ULID,fingerprint:Sha256,state:"pending"\|"approved",may_approve:boolean}>` |
| GET | `/holds` | `List & {unit_id?:Id,lot_id?:Id,batch_id?:Id,active?:boolean}` | `Page<Hold>` |
| GET | `/holds/{id}` | — | `Hold` |
| POST | `/holds/{id}/clear-challenge` | `{serial:S(100),reason:S(1500)}` | `Challenge` |
| POST | `/holds/{id}/clear` | `{serial:S(100),reason:S(1500)} & Credential` | `Hold` |
| GET | `/containment/lots/{id}` | — | `{lot:RawStock,affected_units:Unit[],active_stop:LotStop\|null,history:LotStop[]}` |
| POST | `/containment/lots/{id}/stop` | `Key`, `{reason:S(1000)}` | `LotStop` · 201 |
| POST | `/containment/stops/{id}/release-challenge` | `{reason:S(1000)}` | `Challenge` |
| POST | `/containment/stops/{id}/release` | `{reason:S(1000)} & Credential` | `LotStop` |

```text
Hold = {id:Id,scope:"unit"|"batch"|"lot",unit_id:Id|null,batch_id:Id|null,lot_id:Id|null,step:Id|null,
        kind:string,reason:string,created_by:ActorRef,created_at:Time,cleared_by:ActorRef|null,cleared_at:Time|null}
LotStop = {id:Id,lot_id:Id,reason:string,stopped_by:ActorRef,stopped_at:Time,
           released_by:ActorRef|null,released_at:Time|null,release_reason:string|null}
```

The approval queue submits the same engineering route approval mutation with the selected token and fingerprint. Hold clear and lot release require quality and a payload-bound signature. Existing holds from inspection, tests or stopped lots remain effective until their governing disposition is resolved. A bad-part hold can only close via the case. Scope checks include affected units derived from exact lot bindings. [Containment controller](../backend/app/Http/Controllers/Web/ProductionContainmentController.php) · [Lot stop](../backend/app/Services/Quality/MaterialLotStopService.php) · [Unit quality](../backend/app/Services/Execution/UnitQualityService.php)

### Bad-part cases, rework, scrap and FQC

| Method | Path relative to `/api/mes/v1/quality` | Request | Response data |
| --- | --- | --- | --- |
| GET | `/bad-part-cases` | `List & {status?:BadPartState,work_order_id?:Id,unit_id?:Id}` | `Page<BadPartCase>` |
| POST | `/bad-part-cases/register` | `Key`, `{focus:Focus,binding:BindingRef,defect_code:S(80),quantity:Qty+,reason:S(1500),inspection_id?:Id}` | `BadPartCase` · 201 |
| GET | `/bad-part-cases/{id}` | — | `BadPartCase` |
| POST | `/bad-part-cases/{id}/quarantine-scan` | `Key`, `{code:ScanCode,bin_code:S(100),reason:S(1500)}` | `BadPartCase` |
| POST | `/bad-part-cases/{id}/emergency-reissue` | `Key`, `{warehouse_id:Id,quantity:Qty+,reason:S(1500),substitute_approval_id?:Id}` | `{case:BadPartCase,voucher:Voucher}` · 201 |
| POST | `/bad-part-cases/{id}/link-reinstall` | `Key`, `{focus:Focus,transfer_id:Id,replacement_code:ScanCode,quantity:Qty+}` | `BadPartCase` |
| POST | `/bad-part-cases/{id}/close-challenge` | `{disposition:BadPartDisposition,reason:S(1500)}` | `Challenge` |
| POST | `/bad-part-cases/{id}/close` | `{disposition:BadPartDisposition,reason:S(1500)} & Credential` | `BadPartCase` |
| GET | `/rework` | `List & {unit_id?:Id,status?:ReworkState}` | `Page<Rework>` |
| POST | `/rework` | `Key`, `{unit_id:Id,target_step:Id,test_step:Id,reason:S(1500)}` | `Rework` · 201 |
| POST | `/rework/{id}/claim` | `Key`, `{station_id:Id,scanned_unit:S(100)}` | `Rework` |
| POST | `/rework/{id}/repair` | `Key`, `{station_id:Id,reason:S(1500)}` | `Rework` |
| POST | `/rework/{id}/retest` | `Key`, `{test_id:Id}` | `Rework` |
| GET | `/scrap` | `List & {unit_id?:Id,work_order_id?:Id}` | `Page<ScrapRecord>` |
| POST | `/scrap` | `Key`, `{work_order_id:Id,serial:S(100),approval_reference:S(150),approved_by_name:S(100),approved_on:Date,reason:S(1500)}` | `ScrapRecord` · 201 |
| POST | `/salvage/{binding}/approve` | `Key`, `{reason:S(1000)}` | `Recovery` |
| POST | `/salvage/{binding}/remove` | `Key`, `{part:S(255),reason:S(1000)}` | `Recovery` |
| POST | `/salvage/{binding}/challenge` | `RecoveryDecision` | `Challenge` |
| POST | `/salvage/{binding}/sign` | `RecoveryDecision & Credential` | `Recovery` |
| POST | `/fqc/{unit}/challenge` | `{checks:S(200)[],station_id:Id}` | `Challenge` |
| POST | `/fqc/{unit}/sign` | `{checks:S(200)[],station_id:Id} & Credential` | `{unit:Unit,signature:Signature}` |

```text
BindingRef = {kind:"component"|"preassembly",id:Id}
BadPartState = "registered"|"quarantined"|"replacement_requested"|"reinstalled"|"closed"
BadPartDisposition = "scrap"|"return_to_supplier"|"salvage"
BadPartCase = AuditRef & {id:Id,case_no:string,status:BadPartState,work_order_id:Id,focus:Focus,hold_id:Id,
                          defect_code:string,reason:string,quantity:Qty+,original_binding:BindingRef,
                          inspection_id:Id|null,quarantine_bin_id:Id|null,quarantined_at:Time|null,
                          voucher_id:Id|null,replacement_transfer_id:Id|null,replacement_binding:BindingRef|null,
                          disposition:BadPartDisposition|null,closed_at:Time|null,
                          events:{from:BadPartState|null,to:BadPartState,actor:ActorRef,at:Time}[]}
ReworkState = "open"|"claimed"|"awaiting_retest"|"closed"|"retest_failed"
Rework = {id:Id,unit_id:Id,target_step:Id,test_step:Id,status:ReworkState,reason:string,
          repair_notes:string|null,created_at:Time,repaired_at:Time|null,closed_at:Time|null}
ScrapRecord = AuditRef & {id:Id,work_order_id:Id,unit_id:Id,serial:string,approval_reference:string,
                         approved_by_name:string,approved_on:Date,reason:string}
RecoveryDecision = {passed:boolean,location?:S(100)|null,reason:S(1000)}
Recovery = {binding_id:Id,approved_at:Time|null,removed_at:Time|null,decision:"released"|"rejected"|null,
            recovered_lot_id:Id|null,decided_at:Time|null}
```

Register creates or links one unresolved case for the installed part, captures the original binding, and creates a unit hold. Quarantine requires the physical part and an authorized quarantine bin scan. Removal preserves genealogy and excludes the quarantined stock from reuse. Emergency reissue derives the allowed demand from the case, creates exactly one `emergency_reissue` voucher for that case, and delegates issue and receipt to the warehouse endpoints. Reinstall requires an eligible signed transfer for that voucher, the matching replacement scan and a valid repair pass, then consumes the quantity and creates the replacement binding atomically. Keep the old and new bindings visible. Close requires recorded disposition of the old part, an eligible completed retest where configured, and qualified quality signature. Release only the case hold. Repeat with the same command receipt and reject transitions that skip a state.

Rework invalidates affected passes and advances the applicable cycle. Retest must be recorded against that cycle and pinned policy, with accepted passing results to close. Scrap records its approval reference and signed salvage records the recovered quantity into a linked lot only after inspection. FQC challenge is valid for 120 seconds and binds actor, session, unit, release and checks. Require the FQC permission, permanent line access, all frozen checks and independent reauthentication with PIN or password before recording the FQC signature. Replaying the same successfully committed challenge returns the existing result. [Rework and FQC](../backend/app/Services/Execution/UnitQualityService.php) · [Signature service](../backend/app/Services/Execution/UnitQualitySignature.php) · [Configured retest](../backend/app/Services/Execution/QualityDispositionService.php) · [Salvage](../backend/app/Services/Quality/ComponentRecoveryService.php) · [Scrap registration](../backend/app/Services/Execution/WorkOrderPlanService.php)

## Logistics and trace

### Shipping

| Method | Path relative to `/api/mes/v1/shipping` | Request | Response data |
| --- | --- | --- | --- |
| POST | `/dispatch-scan` | `{barcode:S(100),sales_order?:S(80)}` · lookup only | `{unit_type:ContainerType,identifier:string,rows:DispatchRow[]}` |
| GET | `/shipments` | `List & {status?:ShipmentState,sales_order?:S(80)}` | `Page<Shipment>` |
| POST | `/shipments` | `Key`, `{shipment_no?:ShipmentCode,sales_order:S(80),rows:{line:S(100),serial:S(100)}[]}` | `Shipment` · 201 |
| GET | `/shipments/{id}` | — | `Shipment & {recent_scans:LoadEvent[]}` |
| POST | `/shipments/{id}/load-scan` | `Key`, `{code:ShipmentCode,workstation_id?:Id}` | `LoadReceipt` |
| POST | `/shipments/{id}/items/{item}/unload` | `Key`, `{workstation_id?:Id}` | `LoadReceipt` |
| POST | `/shipments/{id}/confirm` | `Key`, `{short_reason?:S(1000)}` | `{shipment:Shipment,packing_list:PackingList}` |

```text
ContainerType = "carton"|"pallet"
ShipmentCode = S(64) matching ^[A-Za-z0-9][A-Za-z0-9_./-]*$
DispatchRow = {serial:string,choices:{order_no:string,line_no:string,customer_code:string|null,remaining_qty:Count}[]}
ShipmentState = "planned"|"loading"|"confirmed"|"cancelled"
Shipment = {id:Id,shipment_no:string,sales_order:string,status:ShipmentState,items:ShipmentItem[],
            totals:LoadTotals,confirmed_at:Time|null,erp_reference:string|null}
ShipmentItem = {id:Id,unit_type:ContainerType,identifier:string,unit_count:Count,
                loaded_at:Time|null,loaded_by:ActorRef|null}
LoadTotals = {expected:Count,loaded:Count,missing:Count}
LoadEvent = {id:Id,shipment_id:Id,user_id:Id,scanned_code:string,unit_type:ContainerType|null,
             result:"loaded"|"duplicate"|"unexpected"|"unknown"|"blocked"|"removed",
             message:string|null,shipment_item_id:Id|null,scanned_at:Time}
LoadReceipt = {scan:LoadEvent,item:ShipmentItem|null,status:ShipmentState,totals:LoadTotals}
PackingList = {shipment_no:string|null,carton:string|null,pallet:string|null,
               items:{serial:string,product_code:string,carton:string|null,pallet:string|null,
                      sales_line:string|null}[],document_url:URL|null}
```

Shipping is a single page with two explicit steps. Scan sealed stock, resolve sales lines and create a shipment, then scan loading items and confirm within the same page. Only a visible, eligible packed unit with final SN and posted finished-goods receipt can be dispatched. Revalidate all rows, sales-line balance and complete container contents at create, up to 500 serial rows. Default shipment numbers use `MES-` plus a ULID. Loading writes one scan verdict and totals. A recognized scan with `duplicate`, `unexpected`, `unknown` or `blocked` is a recorded 200 outcome without a load change. An impossible transition gives 409. Unload removes a load marker before confirmation. Confirm requires the shipment policy, closed eligible containers and the authorized short-load reason when applicable. It freezes the manifest, stamps shipped units and posts the finished-goods issue once in the same transaction. [Sales dispatch](../backend/app/Services/Execution/SalesDispatchService.php) · [Loading service](../backend/app/Services/Logistics/ShipmentLoadingService.php) · [Scan presenter](../backend/app/Http/Controllers/Concerns/RespondsWithShipmentScans.php)

### Internal genealogy and After-Sales

| Method | Path relative to `/api/mes/v1` | Request | Response data |
| --- | --- | --- | --- |
| GET | `/trace/units` | `{serial:S(255)}` · final SN, PSN or known trace alias | `InternalTrace` |
| GET | `/trace/lots` | `{lot:S(100)}` · exact lot | `{lot:RawStock,where_used:{unit:Unit,binding:BindingRef,quantity:Qty,bound_at:Time,unbound_at:Time\|null}[],holds:Hold[]}` |
| GET | `/trace/units/{unit}/evidence/{evidence}` | — | stored media type, original files as attachments |
| GET | `/trace/inspection-evidence/{evidence}` | — | `application/octet-stream` · original inspection photo bytes |
| GET | `/after-sales/trace` | `{serial:S(255)}` · shipped final SN | `ShippedTrace` |
| GET | `/after-sales/evidence/{id}` | `{serial:S(255)}` · shipped final SN owning the evidence | stored media type, original files as attachments |
| GET | `/after-sales/packing-list` | `{serial:S(255)}` · shipped final SN | `application/pdf` |

```text
GenealogyNode = {binding:BindingRef|null,kind:"unit"|"material"|"preassembly",identifier:string,
                 component_serial:string|null,material:CodeRef|null,revision:string|null,
                 lot_number:string|null,supplier_lot:string|null,quantity:Qty,bound_at:Time|null,
                 unbound_at:Time|null,children:GenealogyNode[]}
TraceInspection = {id:Id,unit_serial:string,step:Id,cycle:Id,result:"ok"|"ng",recorded_at:Time,
                   fields:{id:KeyId,label:string,value:number|boolean|string|null,unit:string|null}[],photos:SheetPhoto[]}
InternalTrace = {unit:Unit,order:Order,aliases:string[],genealogy:GenealogyNode,inspections:TraceInspection[],
                 tests:TestRun[],reworks:Rework[],holds:Hold[],packing:PackingList|null}
ShippedTrace = {serial:string,order:string|null,product:string|null,shipped_at:Time,genealogy:GenealogyNode,
                inspections:TraceInspection[],tests:TestRun[],reworks:Rework[],packing:PackingList|null,
                shipment:{shipment_no:string,erp_reference:string|null,confirmed_at:Time}|null}
```

Internal trace uses existing order visibility and serial or lot policies. After-Sales requires `trace.after-sales`, accepts the normalized final SN of a shipped unit, and exposes only those units and their related shipped trace. Its packing list is scoped to the shipped unit and its containers and excludes unrelated shipment lines and customer data. Build the BOM as the nested, actual installation tree, recursing through preassembly source units. Preserve detached and replaced edges with their timestamps. Traverse evidence only for the requested unit and authorized related nodes, track seen unit IDs on each ancestry path and terminate cycles without dropping their edge. Include recorded inspection values and signed photos, parsed test measurements and authorized downloads of originals, rework and packing. Legacy records may have empty lists, null original evidence and null fields where evidence was never captured. Evidence URLs use the corresponding scope's endpoint and authorization again on every GET. Verify stored original digests before streaming. [Internal trace](../backend/app/Http/Controllers/Web/Admin/TraceabilityController.php) · [Lot genealogy](../backend/app/Services/Traceability/LotWhereUsedService.php) · [Shipped-unit genealogy](../backend/app/Services/Traceability/ShippedUnitTrace.php) · [Original download](../backend/app/Http/Controllers/Web/AfterSalesTraceController.php)

## Wallboard, staffing and shift-time reports

| Method | Path relative to `/api/mes/v1` | Request | Response data |
| --- | --- | --- | --- |
| GET | `/wallboard` | `{line_id?:Id,business_date?:Date,shift_id?:Id}` | `Wallboard` |
| GET | `/wallboard/staffing` | `List & {line_id?:Id,business_date?:Date,shift_id?:Id}` | `Page<Staffing>` |
| PUT | `/wallboard/staffing` | `Key`, `{entry:StaffingRow,version?:Count}` · provide version for an existing row | `Staffing` · 201 on creation, 200 on update |
| POST | `/wallboard/staffing/import-preview` | `StaffingImport` JSON, with canonical or alias keys | `{token:Token,expires_at:Time,rows:StaffingPreview[],can_import:boolean}` |
| POST | `/wallboard/staffing/import` | `Key`, `{token:Token}` | `{inserted:Count,updated:Count,unchanged:Count,rows:Staffing[]}` |
| GET | `/wallboard/staffing/export-template` | `{locale?:"zh-CN"\|"en"}` · defaults to `en` | downloadable `application/json` containing `StaffingImport` in the selected key language |
| GET | `/reports/shift-time` | `{line_id:Id,business_date:Date,shift_id?:Id}` | `ShiftTimeReport` |
| POST | `/reports/shift-time/corrections` | `TimeCorrectionInput` | `TimeCorrection` · 201 |
| POST | `/reports/shift-time/corrections/{id}/approve` | `{note?:S(1000)}` | `TimeCorrection` |

```text
ShiftRef = {id:Id,name:string,start:Time,end:Time,business_date:Date}
Staffing = StaffingRow & {id:Id,line_id:Id,shift_id:Id,version:Count,updated_at:Time,updated_by:ActorRef}
StaffingPreview = {row:Id,entry:StaffingRow|null,line_id:Id|null,shift_id:Id|null,
                   action:"insert"|"update"|"unchanged"|"error",errors:Record<string,string[]>}
Wallboard = {as_of:Time,business_date:Date,lines:WallboardLine[]}
WallboardLine = {line:CodeRef,shift:ShiftRef|null,planned_qty:Count,completed_qty:Count,open_holds:Count,
                 state:string,staffing:Staffing|null,crew_multiplier:number,stations:{id:Id,code:string,state:string}[]}
ShiftTimeReport = {line:CodeRef,business_date:Date,shifts:ShiftTime[],issues:TimeAlert[],holds:TimeAlert[],
                   recorded_man_hours:number,crew_adjusted_man_hours:number,pending_corrections:TimeCorrection[]}
ShiftTime = {shift:ShiftRef,crew_multiplier:number,staffing_id:Id|null,staffing_version:Count|null,
             completed_steps:Count,completed_units:Count,pending:Count,workers:TimeTotal[],equipment:TimeTotal[],
             segments:TimeSegment[],labor_seconds:Count,crew_adjusted_labor_seconds:Count,
             recorded_man_hours:number,crew_adjusted_man_hours:number}
TimeTotal = {id:Id,label:string|null,seconds:Count}
TimeSegment = {id:Id,pass_id:Id,user_id:Id|null,station_id:Id,order_no:string,serial_no:string|null,psn:string|null,step:Id,cycle:Id,
               started_at:Time,ended_at:Time|null,source:string,end_reason:string|null,state:"active"|"missing_end"|"closed"}
TimeCorrectionInput = ({serial:S(128)} | {serial_unit_id:Id}) & {pass_id:Id,segment_id?:Id|null,
                       kind:"person"|"equipment",user_id?:Id|null,started_at:Time,ended_at:Time,reason:S(1000)}
TimeCorrection = {id:Id,pass_id:Id,workstation_id:Id,user_id:Id|null,segment_id:Id|null,requested_by:Id,
                  state:string,reason:string,started_at:Time,ended_at:Time,reviewed_by:Id|null,
                  reviewed_at:Time|null,review_note:string|null}
TimeAlert = {id:Id,order:string|null,reason:string,state:string,started_at:Time,ended_at:Time|null}
```

To correct a reported segment, copy `shifts[].segments[].pass_id` into `pass_id` and the segment's `id` into `segment_id`. Use `serial_no` or the fallback `psn` for `serial`. Omit `user_id` for equipment time. A supervisor other than the requester and the affected worker must approve the correction. [Shift-time controller](../backend/app/Http/Controllers/Api/Mes/Core/ShiftReportController.php)

Require existing line visibility for the display and `execution.supervise` for staffing writes. Resolve the shift occurrence in the plant time zone. The `business_date` is the start date even for a shift that ends after midnight. Version staffing by tenant, business date, line and shift. Preview verifies line and shift codes, resolves only available occurrences, rejects duplicate keys and binds the normalized rows and current revisions to actor, tenant and expiry for 30 minutes. Confirm applies all rows atomically or returns `STALE_PREVIEW` if any row changed. The report uses the staffing value for the reported occurrence with default `crew_multiplier=1` when absent. Include the staffing version in the report. `labor_seconds` sums closed, de-overlapped intervals per worker. `crew_adjusted_labor_seconds` is `labor_seconds × crew_multiplier` rounded half up to whole seconds. Leave raw person totals, equipment time, timestamps and production counts intact. Existing time corrections and exclusions for superseded segments still apply. [Plant overview](../backend/app/Services/Dashboard/PlantOverviewService.php) · [Shift board](../backend/app/Http/Controllers/Web/Production/ShiftBoardController.php) · [Shift report](../backend/app/Services/Execution/ProductionShiftReport.php) · [Production time windows](../backend/app/Services/Execution/ProductionTimeService.php)

## Settings

| Method | Path relative to `/api/mes/v1/settings` | Request | Response data |
| --- | --- | --- | --- |
| GET | `/terminals` | `TerminalFilters` | `TerminalRoster` |
| GET | `/station-terminals` | `List & TerminalFilters` | `Page<TerminalBinding>` with top-level `TerminalRoster` keys |
| POST | `/terminals/{station}/bind` or `/station-terminals/{station}/bind` | `{replace?:boolean,label?:S(80)\|null,replace_terminal_id?:Id\|null}` | `TerminalBindResult` |
| DELETE | `/terminals/{station}/binding` or `/station-terminals/{station}/binding` | `{terminal_id?:Id\|null}` | `TerminalBinding` |
| DELETE | `/terminals/bindings/{terminal}` | — | `{id:Id,workstation_id:Id,label:string\|null}` |
| GET | `/user-badges` | `List & {assigned?:boolean}` | `Page<BadgeAssignment>` |
| POST | `/user-badges/{user}` | `{badge_code:ScanCode}` or `{generate:true}` | `{assignment:BadgeAssignment,generated_code:string\|null}` |
| DELETE | `/user-badges/{user}` | — | `BadgeAssignment` |
| GET | `/users` | `List & {access_mode?:AccessMode,account_type?:AccountType,role?:S(100),line_id?:Id}` | `Page<ManagedUser>` |
| POST | `/users` | `UserInput` | `ManagedUser` · 201 |
| POST | `/users/batch` | `BatchUserInput` | `{created_count:Count,users:ManagedUser[]}` · 201 |
| GET | `/users/{id}` | — | `ManagedUser` |
| PUT, PATCH | `/users/{id}` | `Patch<UserProfile> & {password?:S(512),workbench_login_enabled?:boolean}` | `ManagedUser` |
| PUT | `/users/{id}/roles` | `{role_ids:Id[]}` | `ManagedUser` |
| GET | `/roles` | `List` | `Page<Role>` |
| GET | `/people` | — | `PersonRef[]` |
| GET | `/qualifications` | `{workstation_id?:Id,user_id?:Id,line_id?:Id}` | `Qualifications` |
| POST | `/qualifications` | `{user_id:Id,workstation_id:Id,valid_until:Date,approve_critical?:boolean}` | `StationQualification & {created_at:string\|null}` |
| POST | `/qualifications/{qualification}/approve` | — | `StationQualification & {created_at:string\|null}` |
| DELETE | `/qualifications/{qualification}` | — | `{id:Id}` |
| GET | `/crafts` | — | `{items:Craft[]}` |
| POST | `/crafts` | `CraftInput` | `Craft` · 201 |
| PUT, PATCH | `/crafts/{craft}` | `CraftInput` | `Craft` |
| DELETE | `/crafts/{craft}` | — | `{id:Id}` |
| GET | `/user-crafts` | `{q?:S(120),user_id?:Id,line_id?:Id,craft_id?:Id}` | `UserCraftRoster` |
| PUT | `/user-crafts/{user}` | `{craft_ids:Id[]}` | `UserCrafts` |
| POST | `/user-crafts/batch` | `{mode:"add"\|"replace"\|"remove",user_ids:Id[],craft_ids?:Id[],capability_pack_ids?:Id[]}` | `{updated_count:Count,items:UserCrafts[]}` |
| GET | `/capability-packs` | `{active_only?:boolean}` | `{items:CapabilityPack[],roles:RoleRef[],crafts:CraftOption[]}` |
| POST | `/capability-packs` | `CapabilityPackInput` | `CapabilityPack` · 201 |
| PUT, PATCH | `/capability-packs/{pack}` | `Patch<CapabilityPackInput>` | `CapabilityPack` |
| DELETE | `/capability-packs/{pack}` | — | `{id:Id}` |
| GET | `/shifts` | `List & {scope?:"all"\|"global"\|"line",line_id?:Id,is_active?:boolean}` | `Page<ShiftSetting>` with `ShiftMeta` in `meta` |
| POST | `/shifts` | `ShiftInput` | `ShiftSetting` · 201 |
| PUT, PATCH | `/shifts/{shift}` | `Patch<ShiftInput>` | `ShiftSetting` |
| POST | `/shifts/{shift}/toggle-active` | — | `ShiftSetting` |
| DELETE | `/shifts/{shift}` | — | `{id:Id,deleted:true}` |
| GET | `/label-templates` | `List & {type?:LabelType,is_active?:boolean}` | `Page<Label>` |
| GET | `/label-templates/options` | — | `LabelOptions` |
| POST | `/label-templates/preview-draft` | `LabelDraft` | `application/pdf` |
| POST | `/label-templates` | `LabelInput` | `Label` · 201 |
| PUT, PATCH | `/label-templates/{labelTemplate}` | `LabelInput` | `Label` |
| POST | `/label-templates/{labelTemplate}/default` | — | `Label` |
| GET | `/label-templates/{labelTemplate}/preview` | — | `application/pdf` |
| DELETE | `/label-templates/{labelTemplate}` | — | `{id:Id,deleted:true}` |
| GET | `/lot-sequences` | `List & {purpose?:LotPurpose,product_type_id?:Id,scope?:"all"\|"global"\|"product"}` | `Page<LotSequence>` |
| GET | `/lot-sequences/options` | — | `LotSequenceOptions` |
| POST | `/lot-sequences/preview` | `LotSequenceFormat` | `{preview:string}` |
| POST | `/lot-sequences` | `LotSequenceInput` | `LotSequence` · 201 |
| PUT, PATCH | `/lot-sequences/{lotSequence}` | `Patch<LotSequenceInput>` | `LotSequence` |
| DELETE | `/lot-sequences/{lotSequence}` | — | `{id:Id,deleted:true}` |
| GET | `/erp-sync/status` | — | `ErpSync & {latest_job:JobStatus\|null}` |
| POST | `/erp-sync/trigger` | `Key`, `{source:"purchase"\|"bom"\|"sales"\|"stock"\|"all"}` | `JobStatus` · 202 |
| GET | `/erp-sync/jobs/{id}` | — | `JobStatus` |
| GET | `/audit-logs` | `List & {entity_type?:S(100),entity_id?:Id,user_id?:Id,action?:AuditAction,start_date?:Date,end_date?:Date}` | `Page<AuditEntry>` |
| GET | `/trash` | `{type?:S(100)\|null,q?:S(120)\|null}` | `TrashList` |
| POST | `/trash/{type}/{id}/restore` | — | `{type:string,id:Id}` with top-level `message` |
| GET | `/two-factor` | — | `TwoFactorStatus` |
| POST | `/two-factor/setup` | — | `{secret:string,otpauth_url:string}` |
| POST | `/two-factor/confirm` | `{code:string}` · six digits | `{enabled:true,confirmed_at:Time,recovery_codes:string[]}` |
| POST | `/two-factor/recovery-codes` | `{current_password:S(512)}` | `{recovery_codes:string[],recovery_codes_remaining:Count}` |
| DELETE | `/two-factor` | `{current_password:S(512)}` | `{enabled:false,confirmed_at:null,recovery_codes_remaining:0}` |

```text
TerminalFilters = {q?:S(120),line_id?:Id,bound?:boolean}
TerminalRoster = {lines:CodeRef[],stations:TerminalBinding[],workers:BadgeAssignment[],
                  this_browser_station:Id|null,this_browser_terminal_id:Id|null}
TerminalStation = Station & {execution_capacity:Count}
TerminalDevice = {id:Id,label:string|null}
TerminalBinding = {station:TerminalStation,bound:boolean,bound_at:Time|null,expires_at:Time|null,
                   active_worker:ActorRef|null,bound_count:Count,terminals:TerminalDeviceBinding[]}
TerminalDeviceBinding = TerminalDevice & {bound_at:Time,expires_at:Time,active_worker:ActorRef|null,is_this_browser:boolean}
TerminalBindResult = {station:TerminalStation,binding:TerminalBinding,terminal:TerminalDevice,
                      terminal_url:"/mes/terminal",redirect:"/mes/terminal"}
BadgeAssignment = {user_id:Id,name:string,username:string,personnel_code:string|null,eligible:boolean,assigned:boolean,
                   can_operate_station:boolean,can_material_sign:boolean,can_countersign:boolean}
AccountType = "user"|"workstation"
AccessMode = "workbench"|"workstation"|"badge_only"|"all"
ExecutionGrant = "execution.operate"|"execution.material_sign"|"execution.engineer"|"execution.quality"|
                 "execution.fqc"|"execution.supervise"|"execution.ship"|"execution.device"
WorkbenchPermission = ExecutionGrant|"create work orders"|"edit work orders"|"view work orders"|
                      "receiving.receive"|"receiving.close"|"tab:warehouse"|"warehouse.issue"|"warehouse.inventory"|
                      "inspections.perform"|"inspections.disposition"
UserAssignments = {workstation_id?:Id|null,line_ids?:Id[],force_password_change?:boolean,
                   role_ids?:Id[],roles?:S(100)[],role?:S(100)|null,
                   workbench_permissions?:WorkbenchPermission[],execution_grants?:ExecutionGrant[],permissions?:ExecutionGrant[],
                   craft_ids?:Id[],capability_pack_ids?:Id[]}
UserProfile = UserAssignments & {name:S(255),username:S(50),email?:string|null,account_type:AccountType,worker_id?:Id|null}
UserInput = UserProfile & {password:S(512)}
BatchUserDefaults = UserAssignments & {account_type?:AccountType}
BatchUserRow = BatchUserDefaults & {name:S(255),username:S(50),email?:string|null,password?:string|null}
BatchUserInput = BatchUserDefaults & {default_password?:string|null,users:BatchUserRow[]}
ManagedUser = {id:Id,name:string,username:string,email:string|null,account_type:AccountType,workstation_id:Id|null,
               worker_id:Id|null,line_ids:Id[],lines:CodeRef[],force_password_change:boolean,roles:Role[],
               workbench_login_enabled:boolean,badge_assigned:boolean,workbench_permissions:WorkbenchPermission[],
               effective_permissions:WorkbenchPermission[],execution_grants:ExecutionGrant[],
               craft_ids:Id[],crafts:CraftRef[],last_login_at:Time|null}
Role = {id:Id,name:string,permissions:string[]}
RoleRef = {id:Id,name:string}
PersonRef = ActorRef & {username:string}
WorkstationRef = CodeRef & {line_id:Id,line_code:string|null,line_name:string|null}
Qualification = {id:Id,user_id:Id,assigned_by:Id,approved_by:Id|null,valid_until:Date,updated_at:string|null}
StationQualification = Qualification & {workstation_id:Id}
QualificationNames = {user_name:string,username:string,assigned_by_name:string|null,approved_by_name:string|null}
StationQualificationItem = StationQualification & QualificationNames &
                           {workstation_code:string,workstation_name:string,line_id:Id,line_code:string,line_name:string}
Qualifications = {items:StationQualificationItem[],users:(PersonRef & {line_ids:Id[]})[],workstations:WorkstationRef[],
                  crafts:CraftOption[]}
CraftInput = {name:S(100),description?:S(255)|null}
CraftRef = {id:Id,name:string}
CraftOption = CraftRef & {description:string|null}
Craft = CraftOption & {created_at:string|null,user_count:Count,pack_count:Count}
UserCrafts = {user_id:Id,craft_ids:Id[],crafts:CraftRef[]}
UserCraftRoster = {items:(UserCrafts & {user_name:string,username:string,line_ids:Id[],lines:CodeRef[]})[],
                   users:PersonRef[],lines:CodeRef[],crafts:CraftOption[],packs:CapabilityPack[]}
CapabilityPackInput = CraftInput & {is_active?:boolean,role_ids?:Id[],role_names?:S(100)[],
                                   execution_grants?:ExecutionGrant[],craft_ids?:Id[]}
CapabilityPack = CraftRef & {description:string|null,is_active:boolean,role_ids:Id[],role_names:string[],
                             execution_grants:ExecutionGrant[],craft_ids:Id[],crafts:CraftRef[]}
ShiftInput = {name:S(50),code:S(10),start_time:"HH:mm",end_time:"HH:mm",line_id?:Id|null,
              days_of_week?:integer[]|null,sort_order?:0..65535|null,is_active?:boolean|null}
ShiftSetting = CodeRef & {start_time:"HH:mm",end_time:"HH:mm",days_of_week:integer[],line_id:Id|null,
                          line:CodeRef|null,scope:"global"|"line",is_active:boolean,is_overnight:boolean,
                          sort_order:Count,editable:boolean}
ShiftMeta = {lines:CodeRef[],can_manage:boolean,can_manage_global:boolean}
LabelType = "work_order"|"finished_goods"|"workstation_step"|"pallet"|"serial_unit"|"carton"|"material_lot"
LabelField = "wo_number"|"pallet_no"|"carton_no"|"serial_no"|"psn"|"product"|"quantity"|"barcode"|
             "qr"|"lot"|"material"|"status"|"supplier_lot"|"location"|"prod_date"
LabelLayout = {type:LabelType,size:"100x50"|"80x40"|"62x29"|"100x100"|"150x100",
               barcode_format:"code128"|"code39"|"ean13",fields_config?:Partial<Record<LabelField,boolean>>|null}
LabelDraft = LabelLayout & {name?:S(100)|null}
LabelInput = LabelLayout & {name:S(100),is_default?:boolean,is_active?:boolean}
Label = LabelInput & {id:Id,fields_config:Partial<Record<LabelField,boolean>>,is_default:boolean,is_active:boolean}
LabelOptions = {types:Record<LabelType,string>,sizes:Record<string,string>,barcode_formats:Record<string,string>,
                available_fields:Record<LabelField,string>,fields_by_type:Record<LabelType,LabelField[]>,
                default_fields_by_type:Record<LabelType,Partial<Record<LabelField,boolean>>>,can_manage:boolean}
TrashItem = {type:string,type_label:string,id:Id,label:string,deleted_at:Time,deleted_by:string|null}
TrashList = {items:TrashItem[],counts:Record<string,Count>,type_labels:Record<string,string>,selected_type:string|null}
TwoFactorStatus = {enabled:boolean,confirmed_at:Time|null,recovery_codes_remaining:Count,pending_setup:boolean}
LotPurpose = "unit_serial"|"process_serial"|"lot"
LotResetPeriod = "none"|"yearly"|"monthly"|"daily"|"hourly"
LotSequenceFormat = {product_type_id?:Id|null,pattern?:S(100)|null,prefix?:S(20)|null,suffix?:S(20)|null,
                     year_prefix?:boolean|null,pad_size?:1..10|null,next_number?:1..999999999999|null}
LotSequenceInput = LotSequenceFormat & {name:S(50),purpose?:LotPurpose|null,reset_period?:LotResetPeriod|null}
LotSequenceProduct = {id:Id,code:string,name:string}
LotSequence = {id:Id,name:string,product_type_id:Id|null,product_type:(LotSequenceProduct & {is_active:boolean})|null,
               purpose:LotPurpose,mode:"pattern"|"simple",pattern:string|null,prefix:string,suffix:string|null,
               year_prefix:boolean,pad_size:integer,next_number:integer,reset_period:LotResetPeriod,
               last_reset_key:string|null,next_preview:string,updated_at:Time|null}
LotSequenceOptions = {products:LotSequenceProduct[],pattern_tokens:{token:string,label:string,example:string}[],
                      purposes:Record<LotPurpose,string>,reset_periods:Record<LotResetPeriod,string>}
AuditAction = "created"|"updated"|"deleted"
AuditEntry = {id:Id,entity_type:string,entity_id:Id,user:ActorRef|null,action:AuditAction,created_at:Time,
              changes:{field:string,before:AuditValue,after:AuditValue}[]}
AuditValue = string|number|boolean|null|AuditValue[]|Record<string,AuditValue>
```

Lot sequence settings require a personal account with the Admin role, `execution.engineer`, or `tab:production`. After Sales accounts and accounts awaiting a password change are denied. Lists and writes are scoped to the caller's tenant or standalone installation. Lists sort by name and ID. Search matches the rule name, pattern, prefix, product code, or product name.

Each purpose has at most one active rule per product and one global fallback. A null product selects the global fallback. A pattern must contain exactly one `[seq]` token. Simple mode requires a prefix. Preview renders the supplied counter without saving or applying period resets. Creation defaults to purpose `lot`, 4 digits, counter 1, and no reset. Updates require at least one field. When supplied in an update, purpose, reset period, pad size, next number, and year prefix must be non-null. Updating a counter or changing its reset period initializes the counter for the current period. Deletion is soft and frees the slot. Duplicate rules return 422 with a `product_type_id` error, or 409 on a database uniqueness conflict. Missing or foreign IDs return 404.

Terminal and badge administration require Admin and tenant-scoped targets. Both terminal GETs filter active workstations on active lines by `line_id`, code or name (`q`), and whether at least one binding is active (`bound`). Use `bound=1` or `bound=0` as query values. `/terminals` returns the full filtered roster in `data`. `/station-terminals` returns a paginated `data` array and `meta`, with `lines`, `stations`, `workers`, `this_browser_station` and `this_browser_terminal_id` at the top level. On that alias, `stations` repeats the current page, while `lines` and `workers` cover the tenant roster. The browser IDs come from the active binding cookie and may refer to a workstation outside the filter or page. Each station lists its unexpired bindings in terminal ID order. The summary fields `bound_at`, `expires_at` and `active_worker` use the browser's binding when present and the first active binding otherwise. The station reports additional capability IDs in `capability_ids` and its primary type in `workstation_type_id`. [Settings controller](../backend/app/Http/Controllers/Api/Mes/Core/SettingsController.php)

Bind from the physical station browser. A browser without an active binding can add a terminal to an already-bound workstation. The label is optional. `replace_terminal_id` explicitly selects a terminal on that workstation to replace. A browser already bound to the target must send `replace:true` to renew its own binding, and any provided `replace_terminal_id` must match its current device. A replacement request with a stale browser cookie and no explicit terminal returns 409. A browser bound to another workstation must be unbound first. Binding conflicts return 409 `STATE_CONFLICT`. A successful bind sets the 90-day `station_terminal` cookie, invalidates the personal login, rotates CSRF and returns `X-CSRF-TOKEN` and the terminal URL. Replacing or unbinding a terminal closes its active badge session. The station binding DELETE unbinds all its terminals when `terminal_id` is omitted or null and only that terminal when given. The terminal ID DELETE unbinds one device. Either DELETE clears the browser cookie when it removes that browser's own active binding. Badge revocation also ends the affected worker's terminal session. Return a generated badge code once over the response and omit raw codes from normal reads and audit. [Binding service](../backend/app/Services/Execution/StationBadgeAccess.php)

The qualifications API preserves the optional direct workstation ledger. Its GET returns records in `items` and tenant-scoped selectors for people, workstations and crafts. Filter records by `user_id`, `workstation_id` or `line_id`. A ledger write records an expiry of today or later. Approval of a current ledger record remains an independent action by an eligible reviewer. Ordinary and critical production use the same station access rule and require neither a ledger entry nor ledger approval. [Qualification request](../backend/app/Http/Requests/Api/Mes/Core/QualificationRequest.php) · [Direct qualification service](../backend/app/Services/Execution/UnitQualityService.php)

Execution requires the command's permission and an enabled workstation on an enabled line in the same tenant. A personal operator account gets station access through permanent line membership or active shift support for commands that explicitly allow it. Admin and Supervisor roles keep permanent access to lines in their tenant. Pending unlinked test reports, FQC and repair require permanent access. When a step specifies `craft_id`, the operator needs that personal craft or a valid legacy craft grant at the station. Personal crafts apply across accessible stations. Steps still enforce the unexpired certifications listed in `required_certifications`. Workstation types continue to resolve route-to-workstation assignments. An idempotent command or scan returns 403 if the caller's authorization stamp changed, including changes to line membership, active shift support, personal crafts or active certifications. [Execution assignment checks](../backend/app/Services/Execution/StationAssignments.php) · [Craft checks](../backend/app/Services/Execution/StationCrafts.php) · [Replay authorization](../backend/app/Http/Requests/Api/Mes/Execution/ExecutionReplayAuthorization.php)

#### Shop-floor workers and workbench access

Paths below are relative to `/api/mes/v1/settings`. The worker roster and worker update endpoints exclude workstation accounts and users with the Admin, Supervisor or After Sales role. All reads, line and skill choices, and writes are scoped to the actor's tenant. Personal supervisors may read the roster, manage skills and certificates, and load skill presets. Provisioning workers, assigning lines and badges, and enabling workbench access require Admin.

| Method | Path | Request and effect |
| --- | --- | --- |
| GET | `/workers` | Filter by `q`, `line_id`, `craft_id`, `badge_status=assigned\|unassigned` and paginate with `page`, `per_page`. Data includes `items`, `lines`, `crafts`, `can_manage_workers`. Rows include `has_pin:boolean`, identity, lines, skills, certificates, badge uses and workbench access. Each active line in `lines` includes `material_signer_count:Count`. |
| POST | `/workers` | Supply `employee_code`, `name`, and at least one active `line_ids` entry. Optional `badge_code` defaults to the employee code. Defaults are `issue_badge=true`, `can_operate_station=true`, `can_material_sign=false`. Optional `craft_ids` grants special skills. Accepts `pin` and `clear_pin`. Returns HTTP 201 with the created roster entry. |
| POST | `/workers/batch` | Create 1–200 workers atomically. Supply common lines and optional common badge, use and skill settings. Use `default_pin` for a shared signing PIN. Rows may override lines, uses, skills, `pin` and `clear_pin`. Validation errors identify the zero-based row, for example `workers.1.badge_code`. Returns HTTP 201 with `created_count` and `items` on success. |
| PATCH | `/workers/{user}` | Edit name, lines, special skills and permitted badge uses. Set `pin` or send `clear_pin:true` to remove it. Retain at least one eligible badge use. |
| POST | `/workers/batch-update` | Apply line and/or skill changes to 1–200 `user_ids` using `line_mode` with `line_ids` or `craft_mode` with `craft_ids`. Modes are `add`, `remove`, `replace`. Supervisors use the existing personnel craft endpoints for skill-only changes. |
| POST | `/workers/{user}/enable-workbench` | Supply a new `password`. Optional `force_password_change` defaults to true. May also set `email`, `role_ids` and `workbench_permissions`. Promotion clears the previous PIN, remember token and personal access tokens. |
| POST | `/crafts/presets` | Load four common special skills. Existing names are skipped. Returns `created`, `skipped` and `items`. |

Worker creation links a Worker to a personal account with workbench login disabled. `pin` and `default_pin` accept a string of 4–8 ASCII digits or null. On creation a non-null `pin` takes precedence over the batch default and `clear_pin:true` clears either value. On PATCH, an omitted or null PIN preserves the existing value unless explicitly cleared. For workbench-enabled accounts, supplying a PIN returns 422. The account holder sets it in 账号安全. Administrators may still revoke it with `clear_pin:true`. The server stores a hash and returns only `has_pin`. Configuring a signing PIN allows inspection signing without enabling workbench access. [Worker provisioning](../backend/app/Services/Execution/WorkerProvisioning.php)

`GET /api/mes/v1/settings/workers` computes `lines[].material_signer_count` independently of roster filters and pagination. It counts distinct eligible line members with an active worker record, a matching assigned badge and direct or role-based `execution.material_sign`. A count of zero triggers a staffing warning. [Worker roster](../backend/app/Services/Execution/WorkerRoster.php)

Disabling workbench login invalidates an existing personal session on its next MES request. Badge-based station sessions and badge signatures use their own authorization checks. Badge issue, rebind and revocation use the existing badge endpoints. Ordinary stations use line membership, while operations with special requirements check skills and valid certificates.

The users list accepts `access_mode=workbench|badge_only|workstation|all` and retains the all-account default when omitted. `GET /api/mes/v1/settings/users` returns `workbench_login_enabled`, `badge_assigned`, directly held `workbench_permissions` and read-only `effective_permissions`. The effective list combines direct and role-based permissions, filters to the workbench catalog, removes duplicates and sorts by name. Personal account writes and batch defaults/rows may select module permissions using `workbench_permissions` as an alternative to the legacy grant fields. PATCH accepts a replacement password and a workbench login flag. Disabling access clears the PIN and revokes personal access tokens. Workstation accounts require password login and cannot receive personal skills or grants. Converting a badge-only person to a workstation requires an initial password. After Sales requires an exclusive role and excludes internal grants.

Crafts, personnel assignments and capability packs are scoped to the caller's tenant or standalone installation. Personal Admin and Supervisor accounts and holders of `execution.supervise` can manage crafts and personnel assignments. `execution.engineer` also allows listing, creating, editing and deleting `/crafts` and loading `/crafts/presets`. Personnel assignments require separate authorization. `execution.quality` grants read access to the catalog. The server audits catalog changes. Admin and holders of `execution.supervise` can list packs. Only Admin may create, update or delete packs. Names are unique per tenant within each catalog. A craft deletion returns 422 while it is referenced by a personal assignment, a pack, a legacy qualification craft, a route version, a standard action version, an operation template or a released order snapshot. Pack deletion removes its craft links. Personal grants already applied to accounts persist. Packs may specify either `role_ids` or `role_names`, with up to 100 distinct entries. Admin is excluded from packs, and a pack containing After Sales must use it as its sole role. [Personnel requests](../backend/app/Http/Requests/Api/Mes/Core/PersonnelCapabilityRequest.php) · [Personnel capability service](../backend/app/Services/Execution/PersonnelCapabilities.php)

The personal craft PUT replaces the account's complete list. The batch endpoint accepts 1–200 distinct personal user IDs and up to 200 distinct craft IDs and 50 distinct active pack IDs. It combines explicit crafts with the selected packs' crafts. `add` grants the selected crafts, `remove` revokes them and `replace` sets the complete list. An empty selection clears assignments in replace mode and returns 422 in add or remove mode. Pack roles and execution grants are applied through user provisioning. A failed batch leaves all assignments intact. Foreign or missing user or catalog targets return 404. Invalid craft or pack selections and workstation account targets return 422. [Personnel capability service](../backend/app/Services/Execution/PersonnelCapabilities.php)

Email may be omitted, null or blank at user creation, including batch creation and the legacy web registration form. The server trims email strings, stores blank addresses as null, and validates nonempty addresses for format, the 255-character limit and uniqueness across non-deleted accounts. A user update preserves email when the field is omitted and clears it when the value is null or blank. Managed users return `email: null` when unset. User and role writes apply the current user-management policy and tenant scope. Workstation accounts require an eligible active workstation and the `Operator` role, with personal execution grants reserved for personal accounts. [User validation](../backend/app/Http/Requests/Api/Mes/Core/SettingsRequest.php) · [Registration validation](../backend/app/Http/Requests/RegisterRequest.php) · [Nullable email migration](../backend/database/migrations/2026_12_11_090200_make_users_email_nullable.php)

`POST /users/batch` is an Admin-only creation request for 1–200 rows. Each row supplies its own `name` and `username` and uses its own password or `default_password`, subject to the configured password rules and 512-character limit. Blank passwords are treated as absent. Common account options can be set at the top level and overridden per row. The defaults are `account_type:"user"` and `force_password_change:true`. A row's role option replaces inherited `role_ids`, `roles` or `role` as a group. Its grant option likewise replaces inherited `execution_grants` or `permissions`. A personal account row that overrides a workstation account default drops the inherited workstation ID. Role lists allow up to 100 entries, and line lists allow up to 1,000 distinct IDs. Duplicate usernames and duplicate nonempty emails within the batch are validation errors. All users, roles, line assignments and direct grants commit in one transaction, with returned users in request order. A failed row rolls back the batch. Row-level validation errors use paths such as `users.0.username` and `users.1.workstation_id`. [Settings request](../backend/app/Http/Requests/Api/Mes/Core/SettingsRequest.php) · [Settings controller](../backend/app/Http/Controllers/Api/Mes/Core/SettingsController.php)

Personal user creation, profile updates and batch provisioning accept up to 200 distinct `craft_ids` and 50 distinct active `capability_pack_ids`. Omitted `craft_ids` preserves the user's current crafts, and a supplied list replaces them before pack crafts are added. Pack roles and direct execution permissions are combined with the user's selected roles and permissions in the same transaction. In a batch, each supplied row list replaces its corresponding default list. Workstation rows ignore inherited craft and pack defaults and return 422 for nonempty explicit selections. Managed user responses include the resulting `craft_ids` and `crafts`. [User validation](../backend/app/Http/Requests/Api/Mes/Core/SettingsRequest.php) · [Settings controller](../backend/app/Http/Controllers/Api/Mes/Core/SettingsController.php)

ERP trigger queues integration work for the authorized tenant and reports state without accepting external acknowledgments. Audit output omits credentials, tokens and other protected values. [Audit API](../backend/app/Http/Controllers/Api/V1/AuditLogController.php)

#### Shift schedules and label templates

These settings require a signed-in personal account outside the After Sales role with no pending password change. Admin or `manage system settings` grants shift management. Supervisor or `execution.supervise` also grants read access. The list searches code and name, returns global shifts and shifts on the caller's lines, and includes active line choices in `meta.lines`. Only the standalone scope may write global shifts. A tenant must supply its own `line_id` on creation. Foreign line and shift IDs return 404.

Use distinct weekdays from Monday (1) to Sunday (7). Omitted days on creation or explicit null select every day. New shifts default to active with sort order 0. PostgreSQL smallint columns limit the sort order to 32767. An earlier end time crosses midnight. Adjacent shifts may share a boundary. Overlapping active shifts in the same coverage, including Sunday into Monday, and duplicate codes return 422. Deletion is soft. [Shift controller](../backend/app/Http/Controllers/Api/Mes/Core/ShiftController.php)

The label list requires Admin. Admin or `manage system settings` grants template writes and draft previews. These managers, Supervisors and holders of `execution.engineer` or `tab:production` may read options and preview saved templates. Both previews stream a private PDF with caching disabled. Draft preview persists nothing. Options contain localized names and the allowed fields and defaults for each type.

Both PUT and PATCH require name, type, size and barcode format. The type cannot change. Use `fields_config` or its alias `fields`. On update, omission preserves the configuration. Null resets it to the type defaults. A supplied map disables omitted switches. A serial-unit template needs a barcode or QR code for terminal printing. Setting a default activates it and clears the previous default in that tenant and type. Disabling, unsetting or deleting the current default requires first choosing another. Deleting the last template of a type returns 422. [Label validation](../backend/app/Http/Requests/Api/Mes/Core/LabelTemplateRequest.php) · [Label controller](../backend/app/Http/Controllers/Api/Mes/Core/LabelTemplateController.php)

#### Trash and personal two-factor authentication

Trash requires a personal Admin account or `manage system settings`. Supervisor, Operator, Workstation and After Sales roles are excluded even with that permission. Use a registry key from `type_labels` as `type`. The list returns up to 100 newest matches across visible types. Search checks the record label and deleting user's name. Counts cover all visible deleted records before filtering, omitting zero counts. Restoration checks ownership and account management rights, and restores eligible descendants in one transaction. Earlier independent deletions remain in the trash. Unknown types, foreign rows and already restored IDs return 404. Unique conflicts return 422 and roll back the restore. [Trash controller](../backend/app/Http/Controllers/Api/Mes/Core/TrashController.php)

Two-factor settings apply only to the signed-in personal account, subject to the same password-change and After Sales restrictions. Setup resumes a pending enrollment for that account in the same session. Confirmation requires the current authenticator code and returns eight single-use recovery codes. Regeneration replaces all previous codes. Only confirmation and regeneration return the plaintext codes. Disabling clears enrollment and recovery codes. Invalid codes, expired setup, wrong passwords and incompatible account states return 422. Setup and confirmation each allow 10 requests per minute. Regeneration and disabling each allow 5. [Two-factor controller](../backend/app/Http/Controllers/Api/Mes/Core/TwoFactorSettingsController.php)

## Canonical JSON Schemas

The action schemas describe `parameters` on `ActionInput`. Version these with the standard action. Frozen actions carry the full canonical parameters so later edits to the library, roles, labels or presentation cannot reinterpret a completed record. Apply the cross-field and state checks following each Draft 2020-12 schema.

### `inspection_sheet`

```json
{
  "$schema": "https://json-schema.org/draft/2020-12/schema",
  "title": "InspectionSheet",
  "type": "object",
  "additionalProperties": false,
  "required": ["schema_version", "fields", "photo_policy", "sign_policy"],
  "properties": {
    "schema_version": {"const": 1},
    "fields": {"type": "array", "minItems": 1, "maxItems": 50, "items": {"$ref": "#/$defs/field"}},
    "photo_policy": {"$ref": "#/$defs/photoPolicy"},
    "sign_policy": {"enum": ["none", "self", "self_and_mutual"]},
    "self_role": {"type": "string", "minLength": 1, "maxLength": 100},
    "mutual_role": {"type": "string", "minLength": 1, "maxLength": 100},
    "mutual_craft": {"type": "integer", "minimum": 1, "maximum": 9007199254740991},
    "mutual_reauth": {"type": "boolean"}
  },
  "allOf": [
    {
      "if": {"properties": {"sign_policy": {"const": "none"}}},
      "then": {"properties": {"self_role": false, "mutual_role": false, "mutual_craft": false, "mutual_reauth": false}}
    },
    {
      "if": {"properties": {"sign_policy": {"const": "self"}}},
      "then": {
        "required": ["self_role"],
        "properties": {"mutual_role": false, "mutual_craft": false, "mutual_reauth": false}
      }
    },
    {
      "if": {"properties": {"sign_policy": {"const": "self_and_mutual"}}},
      "then": {"required": ["self_role", "mutual_role", "mutual_craft", "mutual_reauth"]}
    }
  ],
  "$defs": {
    "photoPolicy": {"enum": ["none", "optional", "required"]},
    "valueString": {"type": "string", "minLength": 1, "maxLength": 1000},
    "valueList": {"type": "array", "minItems": 1, "maxItems": 50, "uniqueItems": true},
    "field": {
      "type": "object",
      "additionalProperties": false,
      "required": ["id", "label", "type", "required"],
      "properties": {
        "id": {"type": "string", "pattern": "^[a-z][a-z0-9_]{0,39}$"},
        "label": {"type": "string", "minLength": 1, "maxLength": 120},
        "type": {"enum": ["numeric", "boolean", "enum", "text"]},
        "unit": {"type": "string", "minLength": 1, "maxLength": 30},
        "min": {"type": "number"},
        "max": {"type": "number"},
        "precision": {"type": "integer", "minimum": 0, "maximum": 6},
        "options": {"$ref": "#/$defs/valueList", "items": {"$ref": "#/$defs/valueString"}},
        "ok_values": {"$ref": "#/$defs/valueList"},
        "required": {"type": "boolean"},
        "photo_policy": {"$ref": "#/$defs/photoPolicy"}
      },
      "allOf": [
        {
          "if": {"properties": {"type": {"const": "numeric"}}},
          "then": {"required": ["precision"], "properties": {"options": false, "ok_values": false}},
          "else": {"properties": {"unit": false, "min": false, "max": false, "precision": false}}
        },
        {
          "if": {"properties": {"type": {"const": "boolean"}}},
          "then": {
            "required": ["ok_values"],
            "properties": {"ok_values": {"items": {"type": "boolean"}}, "options": false}
          }
        },
        {
          "if": {"properties": {"type": {"const": "enum"}}},
          "then": {
            "required": ["options", "ok_values"],
            "properties": {"ok_values": {"items": {"$ref": "#/$defs/valueString"}}}
          }
        },
        {
          "if": {"properties": {"type": {"const": "text"}}},
          "then": {"properties": {"options": false, "ok_values": {"items": {"$ref": "#/$defs/valueString"}}}}
        }
      ]
    }
  }
}
```

Field IDs must be unique, limits finite and `min <= max` when both are present. Enum `ok_values` must be a subset of `options`. Submit a JSON number, boolean or string matching each field type exactly. Reject unknown keys, missing required values and numbers with more fractional places than configured. Limits are inclusive. Out-of-range numbers and valid enum, boolean or text values outside `ok_values` are persistable `ng` results. Text without `ok_values` and numbers without limits collect evidence without imposing a verdict. Compare enum and text values case-sensitively after trimming outer whitespace. An omitted optional value contributes no verdict. Field-level photo policies apply to that field, independently of the sheet-level number of photos. Sheet `required` means at least one accepted photo. A field's `required` photo policy requires a photo when that field has a value. Sheet `none` prohibits all photos and conflicts with a field that explicitly allows photos. `self_role` and `mutual_role` are exact role names. `mutual_craft` is a tenant-visible station craft ID. Self signs using reauthentication. Mutual signs using reauthentication when requested by the action.

```json
{
  "schema_version": 1,
  "fields": [
    {"id": "torque", "label": "Torque / 扭矩", "type": "numeric", "unit": "N·m", "min": 2.8, "max": 3.2, "precision": 2, "required": true},
    {"id": "seal", "label": "Seal / 封签", "type": "boolean", "ok_values": [true], "required": true},
    {"id": "surface", "label": "Surface / 外观", "type": "enum", "options": ["clear", "marked"], "ok_values": ["clear"], "required": true, "photo_policy": "required"},
    {"id": "note", "label": "Observation / 记录", "type": "text", "required": false}
  ],
  "photo_policy": "optional",
  "sign_policy": "self_and_mutual",
  "self_role": "Operator",
  "mutual_role": "Operator",
  "mutual_craft": 17,
  "mutual_reauth": true
}
```

### `bind_final_sn`

```json
{
  "$schema": "https://json-schema.org/draft/2020-12/schema",
  "title": "BindFinalSn",
  "type": "object",
  "additionalProperties": false,
  "required": ["schema_version", "input_mode", "require_psn_scan"],
  "properties": {
    "schema_version": {"const": 1},
    "input_mode": {"const": "scan"},
    "require_psn_scan": {"type": "boolean"},
    "sn_prefix": {"type": "string", "minLength": 1, "maxLength": 100},
    "sn_length": {"type": "integer", "minimum": 1, "maximum": 100}
  }
}
```

Example parameters are `{"schema_version":1,"input_mode":"scan","require_psn_scan":true,"sn_prefix":"FG-","sn_length":15}`. Compare prefix and length after canonical SN normalization. If both are given, the normalized prefix cannot be longer than the length. Require a scan of the physically present PSN when `require_psn_scan` is true and otherwise use the established physical-unit focus. At compile time, every applicable route variant that contains `bind_final_sn` must launch a PSN before it, bind at most once and bind before any final-SN-dependent test, FQC or pack operation. Those variants must avoid a second final-SN assignment during initial label confirmation. Routes that already start under a final SN keep their current behavior. Include successful binding in the action progress and enforce it on step completion.

### `execution_shift_staffing`

`StaffingImport` is the entire file. `StaffingRow` is one canonical `rows` item. UTF-8 JSON values carry plant-local codes and dates. A header-only template has an empty `rows` array. Import preview requires at least one row and accepts up to 1000.

```json
{
  "$schema": "https://json-schema.org/draft/2020-12/schema",
  "title": "ExecutionShiftStaffing",
  "type": "object",
  "additionalProperties": false,
  "required": ["template", "version", "rows"],
  "properties": {
    "template": {"const": "execution_shift_staffing"},
    "version": {"const": 1},
    "rows": {"type": "array", "maxItems": 1000, "items": {"$ref": "#/$defs/row"}}
  },
  "$defs": {
    "row": {
      "type": "object",
      "additionalProperties": false,
      "required": ["business_date", "line_code", "shift_code", "crew_multiplier"],
      "properties": {
        "business_date": {"type": "string", "format": "date", "pattern": "^[0-9]{4}-[0-9]{2}-[0-9]{2}$"},
        "line_code": {"type": "string", "minLength": 1, "maxLength": 50},
        "shift_code": {"type": "string", "minLength": 1, "maxLength": 50},
        "headcount": {"type": "integer", "minimum": 0, "maximum": 9999},
        "crew_multiplier": {"type": "number", "minimum": 0.001, "maximum": 100, "multipleOf": 0.001},
        "notes": {"type": "string", "maxLength": 500}
      }
    }
  }
}
```

Normalize one accepted key per field before validating. English aliases are case-insensitive with outer whitespace ignored. Trim outer whitespace for Chinese aliases. Reject unknown keys and multiple names for the same field as row errors, even if their values agree. Validate calendar dates and perform decimal comparisons without binary rounding. Resolve line and shift codes against the plant calendar. `headcount` records the staffing count when known and stays independent of the explicit multiplier. The preview response and all API writes outside the import use the canonical keys. Export in English uses canonical keys. To export a usable Chinese template with the alias keys, populate one example row using a visible valid line and shift occurrence, or return an empty `行` array when none is available.

| Canonical key | English alias | Chinese alias |
| --- | --- | --- |
| `template` | `Template` | `模板` |
| `version` | `Version` | `版本` |
| `rows` | `Rows` | `行` |
| `business_date` | `Business Date` | `生产日期` |
| `line_code` | `Line Code` | `产线编码` |
| `shift_code` | `Shift Code` | `班次编码` |
| `headcount` | `Headcount` | `班组人数` |
| `crew_multiplier` | `Crew Multiplier` | `班组系数` |
| `notes` | `Notes` | `备注` |

```json
{
  "template": "execution_shift_staffing",
  "version": 1,
  "rows": [
    {"business_date": "2026-12-06", "line_code": "A01", "shift_code": "DAY", "headcount": 8, "crew_multiplier": 1.25, "notes": "班组支援"}
  ]
}
```

```json
{
  "模板": "execution_shift_staffing",
  "版本": 1,
  "行": [
    {"生产日期": "2026-12-06", "产线编码": "A01", "班次编码": "DAY", "班组人数": 8, "班组系数": 1.25, "备注": "班组支援"}
  ]
}
```

## Wave 2 接口契约（Batch 2.1 与 2.2）

以下路径默认以 `/api/mes/v1` 为前缀，固定工位使用单独列出的绝对路径。完整方法、参数占位符与控制器见[路由清单](mes-v2-routes.txt)。资源维护使用 GET 列表、POST 创建、PUT 或 PATCH 更新、DELETE 删除，状态动作使用 POST。

### 1. 安灯异常与停线管理

- `GET /andon/summary` 返回未解决异常、紧急异常 `urgent_issues`、进行中停线 `active_downtimes`、当日停机分钟数和操作权限。`/andon/issue-types` 与 `/andon/downtime-reasons` 支持字典维护和 `toggle-active`。
- `GET /andon/issues` 按产线和状态分页。POST 同路径提交 `work_order_id`、`issue_type_id`、`title` 和可选描述。在 `/andon/issues/{issue}` 下依次执行 `acknowledge`、`resolve`、`close`。`GET/POST /andon/issues/{issue}/actions` 查询或新增整改动作，在 `/andon/actions/{action}` 下执行 `start`、`complete`、`verify`。完成者不能自行核验。
- `GET /andon/downtimes` 查询停线。`POST /andon/downtimes/start` 提交产线和停机原因，每条产线只能有一条进行中记录。关联阻断异常解决后才可调用 `POST /andon/downtimes/{downtime}/stop`。
- 固定工位以 `/station-terminal/inline/andon` 为前缀，提供 `GET /options`、`POST /issues`、`POST /downtime/start` 和 `POST /downtime/{downtime}/stop`。请求携带当前工牌会话的 `X-Station-Session`，服务端按绑定工位限定产线。

### 2. 质量统计分析与报废原因

`GET /quality/analytics/overview` 接受 `from`、`to` 和可选 `line_id`，默认近 30 天，含首尾最多 366 天。响应包含一次通过率及日趋势 `fpy`、不合格分析 `ncr`、报废分布 `scrap` 和 `can_manage_reasons`。`/quality/scrap-reasons` 支持分页查询、维护和 `/{scrapReason}/toggle-active`。共享字典对租户只读，仅无租户的管理员或系统设置管理者可写。

### 3. 工装、计量仪器与定期维保

`GET /maintenance/options` 返回选项与管理权限，`GET /maintenance/calibration-alerts` 返回超期和 7 天内到期的仪器明细与数量。`/maintenance/tools`、`/maintenance/schedules`、`/maintenance/events` 分别维护台账、计划和维保工单。计划支持 `/{schedule}/toggle-active` 和 `POST /maintenance/schedules/generate`，后者跳过已有未结工单或本期已生成的计划，返回 `generated_count`。工单支持 `/{event}/start`、`complete`、`cancel`，完工可登记 `actual_cost`、`resolution_notes`、`next_service_at`。

### 4. 工单停复产、在制变更与班组交接班

- `GET /work-orders/{workOrder}/control` 返回停产记录、变更单、选项和编辑、审批权限。同一工单下，`POST /stop` 接收 `type`、`reason` 和可选 `requires_change`，`POST /resume` 可关联已生效的 `change_request_id`，`POST /change-requests` 创建变更草稿。
- `GET /work-orders/change-requests` 按状态分页。对 `/work-orders/change-requests/{changeRequest}` 使用 GET 查看、PUT 或 PATCH 更新草稿，追加 `submit`、`approve`、`reject`、`cancel` 或 `apply` 执行动作。申请人不能审批自己的变更，驳回须填写原因。
- `GET /shift-handovers` 查询历史，`GET /shift-handovers/preview` 预览当前班次产量、报废、在制及差异，可按 `line_id` 限定范围。`POST /shift-handovers` 可携带 `window_start` 与 `notes`。服务端重算快照，拒绝过期班次和同范围同班次的重复确认。

### 5. Reverb 私有实时频道

`GET /me` 的 `realtime_enabled`（`me.realtime_enabled`）在广播驱动为 `reverb` 或 `pusher` 时为真。私有频道 `mes.tenant.{tenant}.{topic}` 使用租户 ID，无租户时使用 `g`。主题为 `wallboard`、`orders`、`quality`、`andon`、`maintenance`、`terminal`，服务端逐主题鉴权。提交后发送 `mes.updated`，Echo 监听 `.mes.updated`。消息仅含 `topic`、固定原因码 `reason`、可空 `entity_id` 与时间 `at`。客户端按原接口权限重新读取数据，保留原有轮询或手动刷新。

### 6. 开放集成中心

- `/settings/webhooks` 维护回调。对 `/{webhook}` 可执行 `toggle`、`test`，通过 `GET /settings/webhooks/{webhook}/deliveries` 分页查看投递记录。测试成功表示已入队。自动生成的签名密钥仅在创建响应的 `signing_secret_once` 中返回。仅无租户管理员可通过 `PUT /settings/webhooks/allowlist` 更新内网白名单 `entries`。
- `/settings/api-keys` 管理密钥的权限范围 `scopes`、来源限制 `ip_allowlist` 与有效期 `expires_at`。仅创建响应包含 `plaintext_key`，后续查询提供前缀。`POST /settings/api-keys/{apiKey}/toggle` 启停密钥，DELETE 吊销密钥并停用关联回调。

## Wave 3 接口契约

个人工作台使用 `/api/mes/v1` 前缀，固定工位使用下文列出的绝对路径。以下接口按租户和业务权限校验资源归属，售后账号不可访问。完整方法、路径参数和控制器见[路由清单](mes-v2-routes.txt)。

### 1. 可视化甘特排程与产能负荷

`/api/mes/v1/planning` 下的排程接口允许有工单查看权限的用户读取。管理员、主管以及具备 `execution.supervise`、`create work orders` 或 `edit work orders` 权限的用户可编辑。工单和产线均受当前用户的可见范围限制。

| 方法与相对路径 | 请求与响应 |
| --- | --- |
| `GET /schedule` | 可传 `start_date`、`line_id` 和 `view_mode`（`daily`、`weekly`、`monthly`，默认周视图）。返回 `can_edit`、日期范围、产线、班次、已排工单 `work_orders`、待排工单 `backlog_orders`、缺料标记及维保时段。 |
| `PUT 或 PATCH /schedule/orders/{workOrder}` | 调整 `line_id`、`priority`（1 至 5）、计划起止时间、交期、周次、班次或附加排程。传入 `extra_placements` 时按完整列表替换，最多 20 项。 |
| `PATCH /schedule/orders/{workOrder}/resize` | 调整 `planned_start_at`、`planned_end_at`、`end_date` 或 `end_shift_number`。计划结束时间必须晚于开始时间。 |
| `GET /schedule/changes` | `limit` 为 1 至 100，默认 50。按最新变更优先返回 `before`、`after`、操作人及撤销时间。 |
| `POST /schedule/changes/{change}/undo` | 恢复变更前的排程。已撤销或当前排程与变更后快照不符时返回 422。 |
| `GET /capacity` | 按 `axis`（`line`、`workstation`）及 `granularity`（`day`、`week`）查询。可传 `line_id`、`start_date`、`days`（1 至 90，默认 14）或 `weeks`（1 至 26，默认 8）。返回 `grid.buckets` 和 `grid.resources`，单元格含日历、可用和计划工时，未估算数量及负荷率 `load_pct`。无可用工时时负荷率为 `null`。 |
| `GET /capacity/cell-orders` | 必传 `line_id`、`start`、`end`，日期含首尾，最多 7 天。返回该产线时段内的 `orders`、各工单工时及未估算标记。 |

调整与撤销成功后返回 `work_order_id`、`change_log_id` 和 `conflict`。同产线时段重叠时返回 409 和 `SCHEDULE_CONFLICT`，用户确认后可带布尔值 `force_conflict=true` 重试。已锁版下达的工单仍禁止跨线调度，含附加排程，违反时返回 422。

### 2. 工程文档管理与交互式 3D / HTML 签名查看器

- `GET /api/mes/v1/engineering/documents` 必传 `entity_type` 和 `entity_id`。支持 `product_type`、`product_revision`、`process_template`、`template_step`、`material` 和 `subassembly`。管理员、主管、工艺工程师或持有 `manage engineering documents` 权限的用户可维护文档，另有 `execution.quality`、`view engineering documents` 或 `view work orders` 权限之一即可读取。
- 同路径 POST 使用 `multipart/form-data`，除归属字段外必传 `file`、`revision`，可传 `document_type`、`effective_from`、`effective_to` 和 `entry_point`。成功返回 201。对 `/{document}/release` 和 `/{document}/obsolete` 发起 POST，状态依次为草稿、已发布、已作废。`DELETE /{document}` 仅允许删除从未发布的文档，非法状态转换返回 422。
- 个人流转卡通过 `GET /api/mes/v1/orders/{workOrder}/engineering-documents` 读取下达时冻结的文档快照，包含 `document_id`、`revision`、`package_type`、`checksum` 等。固定工位通过 `GET /station-terminal/inline/engineering-documents/orders/{workOrder}` 读取同一快照，工单必须属于绑定产线。工位请求须携带当前工牌的 `X-Station-Session`，会话不匹配返回 409。只读请求不锁定工位绑定行，响应禁止缓存。
- 上述三种列表路径均可追加 `/{document}/download` 或 `/{document}/viewer-url` 并以 GET 读取。工单入口仅允许访问快照内的文档，越界返回 404。下载接口仅对文件内容匹配的 PDF 和图片允许内联显示，其他文件作为附件下载。交互式 HTML 单文件或 ZIP 包可取得短时签名的 `url` 和 `entry_point`，缺少有效交互入口返回 422。查看器以 `sandbox="allow-scripts"` 隔离内容，静态资源分别签名。签名地址和文件响应使用 `Cache-Control: private, no-store`。

### 3. 测试台多轮日志导入与工业设备联网中心

#### 测试台 JSONL 导入

`POST /api/mes/v1/orders/{workOrder}/testing/import-jsonl` 需要 `execution.device` 权限，每分钟最多 30 次。必传同产线的启用工位 `station_id`，可传 `unit_id`、`step` 限定单台和工序。客户端选择上传 `file`（最大 10 MB）或提交 `jsonl` 文本（最多 2,097,152 个字符）。每个非空行须为 JSON 对象，支持单行原生记录、以 `t=cycle` 开始的紧凑记录和以 `evt=run_start` 开始的事件流，单次最多 200 轮。

格式错误、超限或没有可解析轮次时返回 422。可解析轮次按测试时间排序，逐轮独立提交。已配置报告的工序进入报告匹配流程，其他工序通过测试日志导入流程处理。响应含 `total`、`imported`、`duplicates`、`failed` 和 `results`。每轮以 `line` 标明起始行，`status` 为 `imported`、`duplicate` 或 `failed`，可附带运行号、序列号、判定、报告状态或失败说明。

#### 设备联网

以下路径相对 `/api/mes/v1/connectivity`。管理员及具备 `manage system settings` 或 `tab:connectivity` 权限的用户可管理连接。主管以及仅持有 `execution.supervise` 或 `tab:machine_counters` 权限的用户可访问选项、计数器和监控接口。

- `GET /options` 返回 `can_manage`、`is_admin`、产线、工位、计数来源和工序。对 `/connections` 使用 GET 查询、POST 创建，按 `/{connection}` 使用 GET 查看详情、PUT 或 PATCH 更新、DELETE 删除。创建时提交 `name`、`protocol` 和同名配置对象，协议为 `mqtt`、`modbus` 或 `opcua`，创建后不可切换。响应以 `has_password`、`has_client_key` 标记凭据是否已配置。
- 在 `/connections/{connection}` 下，`POST /toggle` 启停连接，`GET /messages` 分页返回报文编号、主题、处理状态和接收时间。MQTT 使用 `/topics` 维护主题和 `/topics/{topic}/mappings` 维护动作映射，Modbus 与 OPC UA 使用 `/tags` 维护点位。主题和点位支持 GET 列表，映射随主题返回。三类资源均支持 POST 创建，按编号使用 PUT 或 PATCH 更新、DELETE 删除。
- `GET /counters` 查询计数器，`POST /counters/register` 按 `source_type`（`tag` 或 `mapping`）与 `source_id` 注册，新建返回 201，已有通道返回 200。`PUT 或 PATCH /counters/{counter}` 提交 `mode`、`kind`、`workstation_id`、`note` 及可选的 `batch_step_id`。
- 在 `/counters/{counter}` 下，`POST /reset` 需填写 `note` 重设基线，`GET /readings` 分页查询读数。`POST /readings/{reading}/review` 提交 `decision` 与 `note`，选择 `apply` 时须指定 `batch_step_id`，选择 `dismiss` 时忽略读数。仅模拟计数器可用 `POST /simulate` 提交 `value` 及可选的 `timestamp`、`event_id`。
- `GET /monitor` 返回工位状态与运行指标。`POST /monitor/workstations/{workstation}/state` 提交 `state` 和可选 `note`。管理员界面通过 `GET /gateway-tokens` 列出本人网关令牌，POST 同路径提交 `name` 签发，明文仅在创建响应的 `plain_text_token` 中显示一次。`DELETE /gateway-tokens/{token}` 吊销本人网关令牌。
