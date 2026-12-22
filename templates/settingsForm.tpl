<script>
	$(function() {ldelim}
		$('#openGraphSettingsForm').pkpHandler('$.pkp.controllers.form.AjaxFormHandler');
	{rdelim});
</script>

<form class="pkp_form" id="openGraphSettingsForm" method="post" action="{url router=\PKP\core\PKPApplication::ROUTE_COMPONENT op="manage" category="generic" plugin=$pluginName verb="settings" save=true}">
	{csrf}
	{include file="controllers/notification/inPlaceNotification.tpl" notificationId="openGraphSettingsFormNotification"}

	{fbvFormArea id="openGraphSettingsFormArea"}
		{fbvFormSection list=true description="plugins.generic.openGraph.settings.useReducedImage.description"}
			{fbvElement type="checkbox" id="useReducedImage" value="1" checked=$useReducedImage label="plugins.generic.openGraph.settings.useReducedImage"}
		{/fbvFormSection}
	{/fbvFormArea}

	{fbvFormButtons}
</form>
