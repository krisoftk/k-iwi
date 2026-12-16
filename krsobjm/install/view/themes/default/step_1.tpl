<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8" />
<meta name="viewport" content="width=device-width, initial-scale=1" />
<meta name="robots" content="noindex, nofollow" />
<title>K-iwi installation</title>
<style>
	:root { --ink: #10261d; --muted: #5f6f66; --line: #dfe5e0; --bg: #f4f6f3; --card: #fff; --green: #1d7a4f; --green-dark: #12291f; --red: #b42318; --red-bg: #fdecea; --ok-bg: #e7f4ec; }
	* { box-sizing: border-box; }
	body { margin: 0; background: var(--bg); color: var(--ink); font: 15px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; }
	header { background: var(--green-dark); color: #fff; padding: 18px 24px; display: flex; align-items: center; gap: 12px; }
	header .logo { width: 32px; height: 32px; border-radius: 8px; background: var(--green); display: grid; place-items: center; font-weight: 700; }
	header h1 { font-size: 18px; margin: 0; font-weight: 600; }
	main { max-width: 760px; margin: 32px auto; padding: 0 16px 48px; }
	.card { background: var(--card); border: 1px solid var(--line); border-radius: 14px; padding: 24px 28px; margin-bottom: 20px; }
	.card h2 { font-size: 17px; margin: 0 0 4px; }
	.card p.lead { color: var(--muted); margin: 0 0 18px; }
	.row { display: grid; grid-template-columns: 200px 1fr; gap: 6px 16px; align-items: start; margin-bottom: 14px; }
	.row label { padding-top: 8px; font-weight: 600; font-size: 14px; }
	.row .hint { color: var(--muted); font-size: 13px; margin-top: 4px; }
	input[type=text], input[type=password], input[type=email], select { width: 100%; padding: 9px 11px; border: 1px solid var(--line); border-radius: 8px; font: inherit; background: #fbfcfb; }
	input:focus, select:focus { outline: 2px solid rgba(29, 122, 79, .25); border-color: var(--green); }
	.check { display: flex; gap: 8px; align-items: flex-start; padding-top: 8px; }
	.check input { margin-top: 4px; }
	.field-error input, .field-error select { border-color: var(--red); }
	.error { color: var(--red); font-size: 13px; margin-top: 4px; }
	.alert { border-radius: 10px; padding: 12px 16px; margin-bottom: 20px; }
	.alert-error { background: var(--red-bg); color: var(--red); }
	.alert-success { background: var(--ok-bg); color: var(--green); }
	ul.req { list-style: none; padding: 0; margin: 0; }
	ul.req li { padding: 5px 0; display: flex; gap: 10px; }
	ul.req .mark { width: 20px; font-weight: 700; }
	ul.req .ok { color: var(--green); }
	ul.req .no { color: var(--red); }
	ul.req .warn { color: #b26a00; }
	.buttons { display: flex; justify-content: flex-end; gap: 10px; }
	button, a.button { background: var(--green); color: #fff; border: 0; border-radius: 9px; padding: 11px 22px; font: inherit; font-weight: 600; cursor: pointer; text-decoration: none; display: inline-block; }
	a.button.secondary { background: #fff; color: var(--ink); border: 1px solid var(--line); }
	button[disabled] { background: #9fb3a8; cursor: not-allowed; }
	code { background: #eef2ef; padding: 1px 5px; border-radius: 4px; font-size: 13px; }
	@media (max-width: 640px) { .row { grid-template-columns: 1fr; } .row label { padding-top: 0; } }
</style>
</head>
<body>
<header><div class="logo">K</div><h1>K-iwi installation</h1></header>
<main>
<?php if ($done) { ?>
	<div class="card">
		<h2>Installation complete</h2>
		<p class="lead">K-iwi is installed. Log in with the user <strong><?php echo $username; ?></strong> and the password you chose.</p>
		<p>The settings of this installation are in <code>config/local.ini</code>, its address in <code>config/installed.ini</code>: you can change them later from Admin &gt; Settings. This installer no longer opens.</p>
		<div class="buttons">
			<a class="button secondary" href="<?php echo $admin; ?>">Administration</a>
			<a class="button" href="<?php echo $home; ?>">Go to the home page</a>
		</div>
	</div>
<?php } else { ?>
	<?php if (!empty($error['warning'])) { ?>
	<div class="alert alert-error"><?php echo $error['warning']; ?></div>
	<?php } ?>

	<div class="card">
		<h2>Server</h2>
		<p class="lead">The installation will be at <code><?php echo $address; ?></code> (the address this page was opened with).</p>
		<ul class="req">
			<?php foreach ($requirements as $requirement) { ?>
			<li>
				<?php if ($requirement['ok']) { ?><span class="mark ok">&#10003;</span><?php } elseif ($requirement['blocking']) { ?><span class="mark no">&#10007;</span><?php } else { ?><span class="mark warn">!</span><?php } ?>
				<span><?php echo htmlspecialchars($requirement['text'], ENT_QUOTES, 'UTF-8'); ?><?php if (!$requirement['ok'] && $requirement['blocking']) { ?> <strong class="no">(required)</strong><?php } ?></span>
			</li>
			<?php } ?>
		</ul>
	</div>

	<?php if ($blocked) { ?>
	<div class="alert alert-error">Fix the requirements marked &#10007; and reload this page.</div>
	<?php } ?>

	<?php
	$field = function ($name, $label, $type = 'text', $hint = '', $attributes = '') use ($form, $error) {
		echo '<div class="row' . (isset($error[$name]) ? ' field-error' : '') . '"><label for="' . $name . '">' . $label . '</label><div>';
		echo '<input type="' . $type . '" id="' . $name . '" name="' . $name . '" value="' . $form[$name] . '" ' . $attributes . ' />';
		if ($hint !== '') {
			echo '<div class="hint">' . $hint . '</div>';
		}
		if (isset($error[$name])) {
			echo '<div class="error">' . htmlspecialchars($error[$name], ENT_QUOTES, 'UTF-8') . '</div>';
		}
		echo '</div></div>';
	};
	$fieldError = function ($name) use ($error) {
		return isset($error[$name]) ? '<div class="error">' . htmlspecialchars($error[$name], ENT_QUOTES, 'UTF-8') . '</div>' : '';
	};
	?>

	<form method="post" action="<?php echo $action; ?>" autocomplete="off">
		<input type="hidden" name="token" value="<?php echo $token; ?>" />

		<div class="card">
			<h2>Database</h2>
			<p class="lead">Where K-iwi keeps its tables. The database must be empty, or not exist yet if the user may create it.</p>
			<div class="row<?php echo isset($error['db_driver']) ? ' field-error' : ''; ?>">
				<label for="db_driver">Type</label>
				<div>
					<select id="db_driver" name="db_driver">
						<option value="mysql"<?php echo $form['db_driver'] === 'mysql' ? ' selected="selected"' : ''; ?>>MySQL / MariaDB</option>
						<option value="odbc"<?php echo $form['db_driver'] === 'odbc' ? ' selected="selected"' : ''; ?>>ODBC</option>
					</select>
					<?php echo $fieldError('db_driver'); ?>
				</div>
			</div>
			<?php $field('db_host', 'Server', 'text', 'Host name or IP address, e.g. <code>localhost</code>.', 'required="required"'); ?>
			<?php $field('db_port', 'Port', 'text', 'Empty for the default port (3306 for MySQL / MariaDB).', 'inputmode="numeric"'); ?>
			<?php $field('db_name', 'Database name', 'text', '', 'required="required"'); ?>
			<?php $field('db_user', 'User', 'text', '', 'required="required"'); ?>
			<?php $field('db_password', 'Password', 'password', '', 'autocomplete="new-password"'); ?>
			<div class="row">
				<label></label>
				<div class="check">
					<input type="checkbox" id="db_create" name="db_create" value="1"<?php echo $form['db_create'] === '1' ? ' checked="checked"' : ''; ?> />
					<label for="db_create" style="font-weight: normal; padding: 0;">Create the database if it doesn't exist (MySQL / MariaDB, <code>utf8mb4</code>; the user needs the right to create databases)</label>
				</div>
			</div>
		</div>

		<div class="card">
			<h2>Site</h2>
			<p class="lead">You can change these later from Admin &gt; Settings.</p>
			<?php $field('title_application', 'Name of the application', 'text', 'Shown in the menu and in the title of the pages.', 'required="required" maxlength="100"'); ?>
			<div class="row<?php echo isset($error['language']) ? ' field-error' : ''; ?>">
				<label for="language">Default language</label>
				<div>
					<select id="language" name="language">
						<option value="en_GB"<?php echo $form['language'] === 'en_GB' ? ' selected="selected"' : ''; ?>>English</option>
						<option value="it_IT"<?php echo $form['language'] === 'it_IT' ? ' selected="selected"' : ''; ?>>Italiano</option>
					</select>
					<div class="hint">For the users who haven't chosen one.</div>
					<?php echo $fieldError('language'); ?>
				</div>
			</div>
			<div class="row">
				<label></label>
				<div class="check">
					<input type="checkbox" id="use_ssl" name="use_ssl" value="1"<?php echo $form['use_ssl'] === '1' ? ' checked="checked"' : ''; ?> />
					<label for="use_ssl" style="font-weight: normal; padding: 0;">Use HTTPS for the links of the site (tick it if the site has a certificate)</label>
				</div>
			</div>
		</div>

		<div class="card">
			<h2>Administrator</h2>
			<p class="lead">The first user, who can open the administration and create the others.</p>
			<?php $field('admin_username', 'User name', 'text', '', 'required="required" maxlength="20" autocomplete="username"'); ?>
			<?php $field('admin_firstname', 'First name', 'text', '', 'required="required" maxlength="32"'); ?>
			<?php $field('admin_lastname', 'Last name', 'text', '', 'required="required" maxlength="32"'); ?>
			<?php $field('admin_email', 'Email', 'email', '', 'required="required" maxlength="96"'); ?>
			<?php $field('admin_password', 'Password', 'password', 'At least 8 characters.', 'required="required" autocomplete="new-password"'); ?>
			<?php $field('admin_confirm', 'Repeat the password', 'password', '', 'required="required" autocomplete="new-password"'); ?>
		</div>

		<div class="buttons">
			<button type="submit"<?php echo $blocked ? ' disabled="disabled"' : ''; ?>>Install K-iwi</button>
		</div>
	</form>
<?php } ?>
</main>
</body>
</html>
