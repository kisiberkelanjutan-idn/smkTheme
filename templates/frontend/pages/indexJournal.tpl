{include file="frontend/components/header.tpl" pageTitleTranslated=$currentJournal->getLocalizedName()}

{if !empty($kisiThemeActivated)}
<div class="page_index_journal">

	<div class="elife-hero-section">
		<div class="elife-hero-content">
			<h1 class="elife-journal-title">
				{$currentJournal->getLocalizedName()|escape}
			</h1>
			<p class="elife-journal-scope">
				{if $kisiHeroOptions.scopeText}
					{$kisiHeroOptions.scopeText|escape}
				{else}
					Every Result Matters to Enhance Our Perspective, Policy, and Practice in Health, Medicine, and Biomedicine.
				{/if}
			</p>

			<div class="elife-hero-actions">
				<a href="{url router=\PKP\core\PKPApplication::ROUTE_PAGE page="about" op="submissions"}" class="btn-elife-primary">
					{$kisiHeroOptions.primaryCtaLabel|default:"Submit your research"|escape}
				</a>
				<a href="{url router=\PKP\core\PKPApplication::ROUTE_PAGE page="issue" op="archive"}" class="btn-elife-text">
					{$kisiHeroOptions.secondaryCtaLabel|default:"Explore all articles"|escape} &rarr;
				</a>
			</div>

			{if $kisiHeroOptions.acceptanceRate || $kisiHeroOptions.firstDecisionDays || $kisiHeroOptions.acceptDays}
				<div class="elife-metrics">
					{assign var="hasPrevHeroMetric" value=false}
					{if $kisiHeroOptions.acceptanceRate}
						<span><strong>{$kisiHeroOptions.acceptanceRate|escape}</strong> Acceptance Rate</span>
						{assign var="hasPrevHeroMetric" value=true}
					{/if}
					{if $kisiHeroOptions.firstDecisionDays}
						{if $hasPrevHeroMetric}<span class="divider">|</span>{/if}
						<span><strong>{$kisiHeroOptions.firstDecisionDays|escape}</strong> Days to 1st Decision</span>
						{assign var="hasPrevHeroMetric" value=true}
					{/if}
					{if $kisiHeroOptions.acceptDays}
						{if $hasPrevHeroMetric}<span class="divider">|</span>{/if}
						<span><strong>{$kisiHeroOptions.acceptDays|escape}</strong> Days to Accept</span>
					{/if}
				</div>
			{/if}
		</div>
	</div>

	{call_hook name="Templates::Index::journal"}

	<div class="elife-content-container">
		{if $highlights && $highlights->count()}
			{include file="frontend/components/highlights.tpl" highlights=$highlights}
		{/if}

		{if $activeTheme && !$activeTheme->getOption('useHomepageImageAsHeader') && $homepageImage}
			<div class="homepage_image">
				<img src="{$publicFilesDir}/{$homepageImage.uploadName|escape:"url"}"{if $homepageImage.altText} alt="{$homepageImage.altText|escape}"{/if}>
			</div>
		{/if}

		{if $categories && $categories->count() > 0}
			{include file="frontend/components/categoryHeader.tpl" categories=$categories}
		{/if}

		{if $activeTheme && $activeTheme->getOption('showDescriptionInJournalIndex')}
			<section class="homepage_about">
				<a id="homepageAbout"></a>
				<h2>{translate key="about.aboutContext"}</h2>
				{$currentContext->getLocalizedData('description')|strip_unsafe_html}
			</section>
		{/if}

		{if $publishedPublications && $publishedPublications->count()}
			{include file="frontend/objects/latest_article.tpl" articles=$publishedPublications heading="h2"}
		{/if}

		{if !empty($kisiRoleHubGroups)}
			<section class="kisi-role-hub" id="kisiRoleHubSection" aria-label="Journal Guides by Role">
				<div class="kisi-role-tabs-wrap">
					<div class="kisi-role-tabs" role="tablist" aria-label="Role Categories">
						{foreach from=$kisiRoleHubGroups item=rhGroup name=rhLoop}
							<button
								type="button"
								role="tab"
								id="kisi-role-tab-{$rhGroup.key|escape}"
								class="kisi-role-tab-btn{if $smarty.foreach.rhLoop.first} is-active{/if}"
								data-role-target="kisi-role-panel-{$rhGroup.key|escape}"
								aria-selected="{if $smarty.foreach.rhLoop.first}true{else}false{/if}"
								aria-controls="kisi-role-panel-{$rhGroup.key|escape}"
								tabindex="{if $smarty.foreach.rhLoop.first}0{else}-1{/if}"
							>{$rhGroup.label|escape}</button>
						{/foreach}
					</div>
				</div>

				{foreach from=$kisiRoleHubGroups item=rhGroup name=rhPanelLoop}
					<div
						role="tabpanel"
						id="kisi-role-panel-{$rhGroup.key|escape}"
						class="kisi-role-panel{if $smarty.foreach.rhPanelLoop.first} is-active{/if}"
						aria-labelledby="kisi-role-tab-{$rhGroup.key|escape}"
						{if !$smarty.foreach.rhPanelLoop.first}hidden{/if}
					>
						<div class="kisi-role-cards-grid" data-card-count="{$rhGroup.cards|@count}">
							{foreach from=$rhGroup.cards item=rhCard}
								{if $rhCard.url}
									<a href="{$rhCard.url|escape}" class="kisi-role-card">
								{else}
									<article class="kisi-role-card">
								{/if}
									<div class="kisi-role-card-media is-accent-{$rhCard.accent|default:'coral'|escape}">
										{if $rhCard.image}
											<img src="{$rhCard.image|escape}" alt="{$rhCard.imageAlt|default:$rhCard.title|escape}" loading="lazy" decoding="async">
										{else}
											<div class="kisi-role-card-visual" aria-hidden="true"></div>
										{/if}
									</div>
									<div class="kisi-role-card-body">
										<h3 class="kisi-role-card-title">{$rhCard.title|escape}</h3>
										{if $rhCard.description}
											<p class="kisi-role-card-desc">{$rhCard.description|escape}</p>
										{/if}
									</div>
								{if $rhCard.url}
									</a>
								{else}
									</article>
								{/if}
							{/foreach}
						</div>

						{if !empty($kisiIsEditorialAdmin) && empty($rhGroup.fromStaticPage)}
							<div class="kisi-role-admin-hint">
								<span><strong>Mode Editor:</strong> Tab <em>{$rhGroup.label|escape}</em> siap diisi melalui <strong>Website Settings &gt; Static Pages</strong> dengan slug/path <code>{$rhGroup.slug|escape}</code> (pola: Gambar + <code>Heading 3</code> + Paragraf).</span>
							</div>
						{/if}
					</div>
				{/foreach}
			</section>
		{/if}

		{if $issue}
			<section class="elife-latest-articles" style="margin-top: 50px;">
				<a id="homepageIssue"></a>

				<div class="section-header-elife">
					<span class="section-eyebrow">Discover Science</span>
					<h2 class="elife-section-title">
						<span class="title-bold">Latest</span> <span class="title-italic">Research</span>
					</h2>
				</div>

				<div class="elife-current-issue-title" style="font-size: 0.95rem; color: #555; margin-bottom: 30px;">
					{$issue->getIssueIdentification()|escape}
				</div>

				<div class="elife-native-toc">
					{include file="frontend/objects/issue_toc.tpl" heading="h3"}
				</div>

				<div style="margin-top: 30px;">
					<a href="{url router=\PKP\core\PKPApplication::ROUTE_PAGE page="issue" op="archive"}" style="color: #0076c6; text-decoration: none; font-weight: 600; font-size: 1rem;">
						Explore all articles &rarr;
					</a>
				</div>
			</section>
		{else}
			<p>{translate key="current.noCurrentIssueDesc"}</p>
		{/if}

		{if $numAnnouncementsHomepage && $announcements}
			<section class="elife-latest-announcements" style="margin-top: 70px; margin-bottom: 50px; padding-top: 40px; border-top: 2px solid #212121;">
				<div class="section-header-elife">
					<span class="section-eyebrow">Stay Updated</span>
					<h2 class="elife-section-title">
						<span class="title-bold">Latest</span> <span class="title-italic">News &amp; Announcements</span>
					</h2>
				</div>

				<div class="elife-native-announcements">
					{include file="frontend/objects/announcements_list.tpl" numAnnouncements=$numAnnouncementsHomepage}
				</div>

				<div style="margin-top: 25px;">
					<a href="{url router=\PKP\core\PKPApplication::ROUTE_PAGE page="announcement"}" style="color: #0076c6; text-decoration: none; font-weight: 600; font-size: 1rem;">
						View all announcements &rarr;
					</a>
				</div>
			</section>
		{/if}

		{if $additionalHomeContent}
			<div class="additional_content">
				{$additionalHomeContent|strip_unsafe_html}
			</div>
		{/if}
	</div>
</div>
{else}
<div class="pkp_page_content" style="max-width: 680px; margin: 48px auto; padding: 28px 32px; border: 1px solid #cbd5e1; border-radius: 8px; background: #f8fafc; color: #1e293b; text-align: center;">
	<h2 style="margin: 0 0 10px; font-size: 1.25rem;">{translate key="plugins.themes.smkTheme.locked.title"}</h2>
	<p style="margin: 0; font-size: 0.95rem; color: #475569; line-height: 1.6;">{translate key="plugins.themes.smkTheme.locked.message"}</p>
</div>
{/if}

{include file="frontend/components/footer.tpl"}
