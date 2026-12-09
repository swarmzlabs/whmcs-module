{*
 * Existing-customer workspace chooser (v1.26.0) — rendered by
 * swarmz_clientarea() at index.php?m=swarmz&a=choose when a signed-in
 * customer arrives with a prompt. The build starts from a button here, never
 * from the page load. The prompt is shown in full. The first workspace
 * listed is the pick of the host's "Existing Customer Workspace" setting.
 *
 * Unbranded by design: this is the host's client area. Every string comes
 * from the L array (modules/addons/swarmz/lang/<language>.php, English
 * fallback per key). The editor label is the host's own (Reseller Console →
 * Editor Button Label).
 *}
<style>
.swz-choose { max-width: 760px; margin: 10px 0 30px; }
.swz-choose .swz-choose-lede { opacity: .7; margin: 0 0 18px; line-height: 1.5; }
.swz-choose .swz-choose-prompt { margin: 0 0 18px; padding: 10px 14px; border-radius: 10px; background: rgba(0,0,0,.04); font-size: 14px; line-height: 1.5; max-height: 260px; overflow: auto; white-space: pre-wrap; word-break: break-word; }
.swz-choose .swz-choose-prompt b { font-weight: 600; display: block; margin-bottom: 4px; }
.swz-choose .swz-choose-list { list-style: none; margin: 0; padding: 0; }
.swz-choose .swz-choose-item { display: flex; align-items: center; justify-content: space-between; gap: 16px; flex-wrap: wrap; padding: 14px 16px; border: 1px solid rgba(0,0,0,.1); border-radius: 12px; margin: 0 0 10px; background: #fff; }
.swz-choose .swz-choose-name { font-weight: 600; margin: 0; }
.swz-choose .swz-choose-meta { font-size: 12.5px; opacity: .65; margin: 3px 0 0; }
.swz-choose form { margin: 0; }
.swz-choose .swz-choose-new { margin-top: 22px; padding-top: 18px; border-top: 1px solid rgba(0,0,0,.1); display: flex; align-items: center; justify-content: space-between; gap: 16px; flex-wrap: wrap; }
.swz-choose .swz-choose-new p { margin: 0; opacity: .7; }
.swz-choose .swz-choose-error { margin: 0 0 16px; }
.swz-choose .swz-choose-origin { margin: -8px 0 18px; font-size: 14px; }
.swz-choose .swz-choose-origin .btn-link { padding: 0; vertical-align: baseline; }
</style>
<div class="swz-choose">
    <p class="swz-choose-lede">{$L.choose_lede|escape}</p>
    {if $errorMessage}
        <div class="alert alert-warning swz-choose-error">{$errorMessage|escape}</div>
    {/if}
    {if $promptText}
        <div class="swz-choose-prompt"><b>{$L.choose_building|escape}</b>{$promptText|escape}</div>
        <form method="post" action="{$chooserUrl|escape}" class="swz-choose-origin">
            {if $swzFormToken}<input type="hidden" name="token" value="{$swzFormToken}" />{elseif $token}<input type="hidden" name="token" value="{$token}" />{/if}
            <input type="hidden" name="swz_ec_action" value="discard" />
            <input type="hidden" name="swz_ec_prompt" value="{$promptMark|escape}" />
            {$L.choose_from_link|escape} <button type="submit" class="btn btn-link">{$L.choose_discard|escape}</button>
        </form>
    {/if}

    {if $workspaces}
        <ul class="swz-choose-list">
        {foreach from=$workspaces item=ws}
            <li class="swz-choose-item">
                <div>
                    <p class="swz-choose-name">{$ws.product|escape}{if $ws.domain} &mdash; {$ws.domain|escape}{/if} <span class="swz-choose-id">#{$ws.id|escape}</span></p>
                    <p class="swz-choose-meta">{$L.choose_since|escape} {$ws.regdate|escape}{if $ws.last_launch} &middot; {$L.choose_last_opened|escape} {$ws.last_launch|escape}{/if}</p>
                </div>
                <form method="post" action="{$chooserUrl|escape}">
                    {if $swzFormToken}<input type="hidden" name="token" value="{$swzFormToken}" />{elseif $token}<input type="hidden" name="token" value="{$token}" />{/if}
                    <input type="hidden" name="swz_ec_action" value="{if $autoFirst && $ws.is_first}auto{else}open{/if}" />
                    <input type="hidden" name="serviceid" value="{$ws.id}" />
                    <input type="hidden" name="swz_ec_prompt" value="{$promptMark|escape}" />
                    <button type="submit" class="btn {if $ws.is_first}btn-primary{else}btn-default{/if}" title="{$editorButtonLabel|escape}">{$L.choose_build_here|escape} &rarr;</button>
                </form>
            </li>
        {/foreach}
        </ul>
    {else}
        <p>{$L.choose_none|escape}</p>
    {/if}

    <div class="swz-choose-new">
        <p>{$L.choose_new_lede|escape}</p>
        <form method="post" action="{$chooserUrl|escape}">
            {if $swzFormToken}<input type="hidden" name="token" value="{$swzFormToken}" />{elseif $token}<input type="hidden" name="token" value="{$token}" />{/if}
            <input type="hidden" name="swz_ec_action" value="new" />
            <input type="hidden" name="swz_ec_prompt" value="{$promptMark|escape}" />
            <button type="submit" class="btn btn-default">{$L.choose_new|escape}</button>
        </form>
    </div>
</div>
