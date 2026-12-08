<?php
class ModelAdminToolGenerator extends Model {
	public function getDatabases() {
		$databases = array();

		$db = UtilityDB::getDBfromTable('krs_databases');
		$stmt = $db->prepare('SELECT * FROM t:krs_databases');
		$stmt->bindTable("krs_databases", "krs_databases");
		$stmt->execute();

		while ($result = $stmt->fetch()) {
			$databases[] = array('id' => $result['ID'], 'name' => $result['NAME']);
		}

		return $databases;
	}
	
	public function getTables($database) {
		$tables = array();

		$db = UtilityDB::getDBfromTable('krs_tables');
		$stmt = $db->prepare('SELECT * FROM t:krs_tables WHERE database_id = :database');
		$stmt->bindTable("krs_tables", "krs_tables");
		$stmt->bindParam("database", $database, KPDO::TYPE_INTEGER);
		$stmt->execute();
		
		while ($result = $stmt->fetch()) {
			$tables[] = array('id' => $result['ID'], 'name' => $result['NAME']);
		}
		
		return $tables;
	}
	
	// The columns of the table as the schema describes them (also when its
	// database can't be described: from krs_fields), in the form the page
	// shows them; 'primary' and 'auto' let it tick the key and the fields to
	// write on its own.
	public function getDescribeTable($table_id) {
		$fields = array();

		$schema = $this->getTableSchema($table_id);

		if (!$schema) {
			return $fields;
		}

		foreach ($schema->getFields() as $field) {
			if ($field->isPrimaryKey()) {
				$key = 'PRI';
			} elseif ($field->isUnique()) {
				$key = 'UNI';
			} elseif ($field->isIndex()) {
				$key = 'MUL';
			} else {
				$key = '';
			}

			$fields[] = array(
				'field'         => $field->getName(),
				'type'          => $field->getDbType(),
				'is_null'       => $field->isNullable() ? 'YES' : 'NO',
				'key'           => $key,
				'default_value' => $field->getDefault() === null ? '' : (string) $field->getDefault(),
				'extra'         => $field->isAutoIncrement() ? 'auto_increment' : '',
				'primary'       => $field->isPrimaryKey(),
				'auto'          => $field->isAutoIncrement(),
			);
		}

		return $fields;
	}

	// the TableSchema of the krs_tables row $table_id, null if there's none
	// or its table can't be described
	public function getTableSchema($table_id) {
		$table = $this->getTable($table_id);

		if (!$table || !$this->schema->hasTable($table['NAME'])) {
			return null;
		}

		$schema = $this->schema->table($table['NAME']);

		return $schema->getId() == $table['ID'] ? $schema : null;
	}
	
	private function getTable($id) {
		$db = UtilityDB::getDBfromTable('krs_tables');
		$stmt = $db->prepare('SELECT * FROM t:krs_tables WHERE id = :id');
		$stmt->bindTable("krs_tables", "krs_tables");
		$stmt->bindParam("id", $id, KPDO::TYPE_INTEGER);
		$stmt->execute();
	
		return $stmt->fetch();
	}
	
	/**
	 * The form of the generator checked against the schema, with the names
	 * of the columns as the table has them: they end up in the generated
	 * code, so only real columns with plain names (letters, digits, _). On
	 * an error returns null and sets $error to array(field of the form,
	 * language key[, parameter]).
	 */
	public function normalize(array $data, &$error) {
		$error = null;
		$schema = $this->getTableSchema(isset($data['table_id']) ? $data['table_id'] : 0);

		if (!$schema) {
			$error = array('table_id', 'error_table_schema');
			return null;
		}

		// the generated code reads the table with $this->orm->table(): a
		// table per tenant needs forTenant(), which the generator doesn't write
		if ($schema->isPerTenant()) {
			$error = array('table_id', 'error_table_tenant');
			return null;
		}

		if (!$this->plainName($schema->getName())) {
			$error = array('table_id', 'error_table_name');
			return null;
		}

		$fields = array();

		foreach (isset($data['fields']) && is_array($data['fields']) ? $data['fields'] : array() as $field) {
			$column = is_array($field) && isset($field['field']) && is_string($field['field']) ? $schema->getField($field['field']) : null;

			if (!$column || !$this->plainName($column->getName())) {
				$error = array('fields', 'error_fields_unknown');
				return null;
			}

			$fields[$column->getName()] = array('field' => $column->getName()) + array_intersect_key($field, array_flip(array('check', 'key_check', 'field_insert_check', 'field_search_check')));
		}

		$data['fields'] = $fields;

		// update and delete go through the ORM, which finds a row by its
		// primary key: the key of the form must be that one
		if (!empty($data['insert_check']) || !empty($data['delete_check'])) {
			$primary = array();

			foreach ($schema->getPrimaryKey() as $field) {
				$primary[] = $field->getName();
			}

			if (!$primary) {
				$error = array('fields_key', 'error_no_primary_key');
				return null;
			}

			$keys = $this->checkedFields($data, 'key_check');

			sort($keys);
			$sorted = $primary;
			sort($sorted);

			if ($keys !== $sorted) {
				$error = array('fields_key', 'error_fields_key_primary', implode(', ', $primary));
				return null;
			}
		}

		$relationships = array();

		foreach (isset($data['relationship']) && is_array($data['relationship']) ? $data['relationship'] : array() as $relationship) {
			$foreign = is_array($relationship) && isset($relationship['foreignkey']) && is_string($relationship['foreignkey']) ? $schema->getField($relationship['foreignkey']) : null;
			$target = is_array($relationship) && isset($relationship['table_id']) ? $this->getTableSchema($relationship['table_id']) : null;
			$id = $target && isset($relationship['primarykey_id']) && is_string($relationship['primarykey_id']) ? $target->getField($relationship['primarykey_id']) : null;
			$label = $target && isset($relationship['primarykey_label']) && is_string($relationship['primarykey_label']) ? $target->getField($relationship['primarykey_label']) : null;

			if (!$foreign || !$id || !$label || !$this->plainName($target->getName()) || !$this->plainName($foreign->getName()) || !$this->plainName($id->getName()) || !$this->plainName($label->getName())) {
				$error = array('relationship', 'error_relationship');
				return null;
			}

			// one autocomplete per related table: autocomplete<Table>()
			foreach ($relationships as $other) {
				if (strcasecmp($other['table_name'], $target->getName()) === 0) {
					$error = array('relationship', 'error_relationship');
					return null;
				}
			}

			$relationships[] = array(
				'foreignkey'       => $foreign->getName(),
				'table_name'       => $target->getName(),
				'primarykey_id'    => $id->getName(),
				'primarykey_label' => $label->getName(),
			);
		}

		if ($relationships) {
			$data['relationship'] = $relationships;
		} else {
			unset($data['relationship']);
		}

		return $data;
	}

	private function plainName($name) {
		return (bool) preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name);
	}

	public function generator($data) {
		$table = $this->getTable($data['table_id']);
		$module = $data['module'];
		
		$this->makeStructure($module);
		$this->createInstall($module, $table, $data);
		$this->createModel($module, $table, $data);
		$this->createView($module, $table, $data);
		$this->createController($module, $table, $data);
		$this->createLanguage($module, $table, $data);
	}
	
	private function makeStructure($module) {
		if (!file_exists(DIR_MODULE . $module)) {
			mkdir(DIR_MODULE . $module);
			mkdir(DIR_MODULE . $module . '/model');
			mkdir(DIR_MODULE . $module . '/view');
			mkdir(DIR_MODULE . $module . '/controller');
			mkdir(DIR_MODULE . $module . '/installation');
			mkdir(DIR_MODULE . $module . '/language');
		}
	}
	
	// A single installation/install.php per module (the one the admin's Modules
	// page looks for) and an installation/menu_<table>.php for each generated
	// table, which install.php collects: generating a second table in the same
	// module adds its items instead of creating another installer.
	private function createInstall($module, $table, $data) {
		$Table = str_replace('_', '', ucfirst(strtolower($table['NAME'])));

		$insert_item = '';

		if (!empty($data['insert_check'])) {
			// title in the default language: it's also the key of createLanguage()'s menu.php files
			$title = addcslashes($this->textAdd($this->defaultLanguage()) . ' ' . $Table, "\\'");

			$insert_item = "\r\n\tarray('" . $title . "', '" . $title . "', '" . strtolower($table['NAME']) . "/insert', '0', 'mvc'),";
		}

		$file_menu = str_replace(
			array('{Table}', '{table}', '{insert.item}'),
			array($Table, strtolower($table['NAME']), $insert_item),
			file_get_contents(DIR_LIBRARY . 'generator/menu_file.dat')
		);

		file_put_contents(DIR_MODULE . $module . '/installation/menu_' . strtolower($table['NAME']) . '.php', $file_menu);

		$file_install = str_replace(
			array('{Module}', '{module}', '{delete.table}'),
			array(
				str_replace('_', '', ucfirst(strtolower($module))),
				$module,
				(isset($data['delete_table']) && $data['delete_table']) ? '' : 'array(\'delete.table\' => false)'
			),
			file_get_contents(DIR_LIBRARY . 'generator/install_file.dat')
		);

		file_put_contents(DIR_MODULE . $module . '/installation/install.php', $file_install);
	}
	
	private function createModel($module, $table, $data) {
		$Table = str_replace('_', '', ucfirst(strtolower($table['NAME'])));

		$keys = $this->checkedFields($data, 'key_check');
		$inserts = $this->checkedFields($data, 'field_insert_check');

		// Search Part: the filters become ORM conditions ("starts with")
		$filters = array();
		if (!empty($data['search_check'])) {
			foreach ($this->checkedFields($data, 'field_search_check') as $name) {
				$filters[] = "if (isset(\$data['filter_$name']) && is_scalar(\$data['filter_$name']) && \$data['filter_$name'] !== '') {\n"
					. "\t\t\$where['$name LIKE'] = addcslashes(\$data['filter_$name'], '%_\\\\') . '%';\n"
					. "\t}";
			}
		}
		$filters_query = implode("\n\n\t", $filters);

		$replace = array(
			'{Module}'          => str_replace('_', '', ucfirst(strtolower($module))),
			'{module}'          => strtolower($module),
			'{Table}'           => $Table,
			'{table}'           => $table['NAME'],
			'{filters_query}'   => $filters_query,
			// rows in the order of the key, so that the pages don't change between requests
			'{order}'           => $keys ? var_export(implode(', ', $keys), true) : 'null',
			'{insert_fields}'   => $this->phpList($inserts),
			'{key_fields}'      => $this->phpList($keys),
		);

		// a method of the class: one tab more from its second line on (the
		// placeholder in model_file.dat has the first one)
		$part = function ($template) use ($replace) {
			$text = str_replace("\r\n", "\n", strtr(file_get_contents(DIR_LIBRARY . 'generator/' . $template), $replace));

			return str_replace("\n", "\r\n", preg_replace('/\n(?=[^\n])/', "\n\t", rtrim($text)));
		};

		$file_model = strtr(file_get_contents(DIR_LIBRARY . 'generator/model_file.dat'), $replace + array(
			'{search_model}'     => $part('model_search.dat'),
			'{insert_model}'     => !empty($data['insert_check']) ? $part('model_insert.dat') : '',
			'{delete_model}'     => !empty($data['delete_check']) ? $part('model_delete.dat') : '',
			'{pagination_model}' => !empty($data['pagination_check']) ? $part('model_pagination.dat') : '',
			'{key_model}'        => (!empty($data['insert_check']) || !empty($data['delete_check'])) ? $part('model_key.dat') : '',
		));

		file_put_contents(DIR_MODULE . $module . '/model/' . strtolower($table['NAME']) . '.php', $file_model);
	}

	// the names of the fields with the box $flag ticked, in the order of the form
	private function checkedFields($data, $flag) {
		$names = array();

		foreach ($data['fields'] as $field) {
			if (!empty($field[$flag])) {
				$names[] = $field['field'];
			}
		}

		return $names;
	}

	// 'A', 'B': the names as PHP strings, for an array(...) of the generated code
	private function phpList(array $names) {
		return implode(', ', array_map(function ($name) {
			return var_export((string) $name, true);
		}, $names));
	}
	
	private function createView($module, $table, $data) {
		$view = fopen(DIR_MODULE . $module . '/view/' . strtolower($table['NAME']) . '.tpl', 'w');
		
		$file_view = file_get_contents(DIR_LIBRARY . 'generator/view_file.dat');
		
		// View Part
		$fields_count = 0;
		$head_fields = '';
		$body_fields = '';
		foreach ($data['fields'] as $field) {
			if (isset($field['check'])) {
			    $fields_count++;
			    
				$head_fields .= '<th class="text-left"><?php echo $text_' . $field['field'] . '; ?></th>';
				
				$body_fields .= '<td class="text-left"><?php echo esc($' . strtolower($table['NAME']) . '[\'' . $field['field'] . '\']); ?></td>';
			}
		}
		
		// Search Part
		$form_search = '';
		$script_search = '';
		if (isset($data['search_check'])) {
			$script_search = '
			<script type="text/javascript"><!--
				$(\'#button-filter\').on(\'click\', function() {
					url = \'<?php echo $action_search; ?>\';';
			
			foreach ($data['fields'] as $field) {
				if (isset($field['field_search_check'])) {
					$form_search .= '
					<div class="row">
						<div class="col-sm-12">
							<div class="form-group">
								<label class="control-label" for="input-' . $field['field'] . '"><?php echo $text_' . $field['field'] . '; ?></label>
								<input type="text" name="filter_' . $field['field'] . '" value="<?php echo esc($filter_' . $field['field'] . '); ?>" placeholder="<?php echo $text_' . $field['field'] . '; ?>" id="input-' . $field['field'] . '" class="form-control" />
						  	</div>
						</div>
					</div>';
					
					$script_search .= '
					var filter_' . $field['field'] . ' = $(\'input[name=\\\'filter_' . $field['field'] . '\\\']\').val();
						
					if (filter_' . $field['field'] . ') {
						url += \'&filter_' . $field['field'] . '=\' + encodeURIComponent(filter_' . $field['field'] . ');
					}';
				}
			}
			
			$script_search .= '
					actionKAJAX(url);
				});
				
				$(\'#button-reset\').click(function() {
					var form = $(\'#form-search\');
				
					form.find(\'input[type=text]\').each(function() {
						$(this).val(\'\');
					});
		
					$(\'#button-filter\').trigger(\'click\');
		
					return false;
				});
			//--></script>';
		}
		
		// Insert/Update Part
		$head_update = '';
		$body_update = '';
		$script_update = '';
		if (isset($data['insert_check'])) {
		    $fields_count++;
		    
			$head_update = '<td></td>';
			
			$body_update .= '<td><form action="<?php echo $action_update; ?>" method="post">';
			foreach ($data['fields'] as $field) {
				if (isset($field['key_check'])) {
					$body_update .= '<input type="hidden" name="' . $field['field'] . '" value="<?php echo esc($' . strtolower($table['NAME']) . '[\'' . $field['field'] . '\']); ?>" />';
				}
			}
			$body_update .= '<input class="update" type="submit" value="<?php echo $button_edit; ?>" /></form></td>';
			
			$script_update = '
			<script type="text/javascript"><!--
				$(\'.update\').click(function() {
					var form = $(this).parent();
					actionKAJAX(form.attr(\'action\'), form.serialize());
					return false;
				});
			//--></script>';
		}
		
		// Delete Part
		$head_delete = '';
		$body_delete = '';
		$script_delete = '';
		if (isset($data['delete_check'])) {
		    $fields_count++;
		    
			$head_delete = '<td></td>';
			
			$body_delete .= '<td><form action="<?php echo $action_delete; ?>" method="post">';
			foreach ($data['fields'] as $field) {
				if (isset($field['key_check'])) {
					$body_delete .= '<input type="hidden" name="' . $field['field'] . '" value="<?php echo esc($' . strtolower($table['NAME']) . '[\'' . $field['field'] . '\']); ?>" />';
				}
			}
			$body_delete .= '<input class="delete" type="submit" value="<?php echo $button_delete; ?>" /></form></td>';
			
			$script_delete = '
			<script type="text/javascript"><!--
				$(\'.delete\').click(function() {
					if (confirm(<?php echo json_encode($text_confirm); ?>)) {
						var form = $(this).parent();
						actionKAJAX(form.attr(\'action\'), form.serialize());
					}
	
					return false;
				});
			//--></script>';
		}
		
		$autocomplete_view = '';
		if (isset($data['relationship'])) {
			foreach ($data['relationship'] as $relationship) {
				$table_many = str_replace('_', '', ucfirst(strtolower($relationship['table_name'])));
					
				$function = '
				<script type="text/javascript"><!--
					$("input[name=\'filter_' . $relationship['foreignkey'] . '\']").autocomplete({
						source: function( request, response ) {
							$.ajax({
								url: "<?php echo $action_autocomplete' . $table_many . '; ?>",
								type: "POST",
								dataType: "json",
								data: {
									filter: {\'' . $relationship['primarykey_label'] . '\':request.term}
								},
								success: function( data ) {
									response( $.map( data, function( item ) {
										return {
											label: item.'. $relationship['primarykey_label'] . ',
											value: item.'. $relationship['primarykey_id'] . '
										};
									}));
								}
							});
						},
						select: function(event, ui) {
							$(this).parent().find(\'span\').remove();
							$(this).after($(\'<span>\').text(ui.item.label));
						}
					});
				//--></script>';
					
				$autocomplete_view .= $function . "\n";
			}
		}
		
		$find = array(
			'{Module}',
			'{module}',
			'{Table}',
			'{table}',
			'{form_search}',
		    '{fields_count}',
			'{head_fields}',
			'{head_update}',
			'{head_delete}',
			'{body_fields}',
			'{body_update}',
			'{body_delete}',
			'{script_search}',
			'{script_update}',
			'{script_delete}',
			'{autocomplete_view}'
		);
		
		$replace = array(
			str_replace('_', '', ucfirst(strtolower($module))),
			strtolower($module),
			str_replace('_', '', ucfirst(strtolower($table['NAME']))),
			strtolower($table['NAME']),
			$form_search,
		    $fields_count,
			$head_fields,
			$head_update,
			$head_delete,
			$body_fields,
			$body_update,
			$body_delete,
			$script_search,
			$script_update,
			$script_delete,
			$autocomplete_view
		);
		
		$file_view = str_replace($find, $replace, $file_view);
			
		fwrite($view, $file_view);
		fclose($view);
		
		if (isset($data['insert_check'])) {
			$view_form = fopen(DIR_MODULE . $module . '/view/' . strtolower($table['NAME']) . '_form.tpl', 'w');
			
			$file_view_form = file_get_contents(DIR_LIBRARY . 'generator/view_form_file.dat');
			
			$schema = $this->getTableSchema($data['table_id']);

			$field_input = '';
			foreach ($data['fields'] as $field) {
				if (isset($field['field_insert_check'])) {
					$name = $field['field'];
					$column = $schema->getField($name);

					$field_input .= '
					<div class="row">
						<div class="col-sm-10">
							<div class="form-group<?php echo isset($error_fields[\'' . $name . '\']) ? \' has-error\' : \'\'; ?>">
								<label class="col-sm-2 control-label" for="' . $name . '"><?php echo $text_' . $name . '; ?></label>
								<div class="col-sm-10">
									' . $this->formInput($column) . '
									<?php if (isset($error_fields[\'' . $name . '\'])) { ?>
									<div class="text-danger"><?php echo esc($error_fields[\'' . $name . '\']); ?></div>
									<?php } ?>
								</div>
							</div>
						</div>
					</div>';
				}
			}
			
			$field_hidden = '';
			foreach ($data['fields'] as $field) {
				if (isset($field['key_check'])) {
					$field_hidden .= '<input type="hidden" name="' . $field['field'] . '" value="<?php echo esc($' . $field['field'] . '); ?>"/>';
				}
			}
			
			$autocomplete_view = '';
			if (isset($data['relationship'])) {
				foreach ($data['relationship'] as $relationship) {
					$table_many = str_replace('_', '', ucfirst(strtolower($relationship['table_name'])));
					
					$function = '$("input[name=\'' . $relationship['foreignkey'] . '\']").autocomplete({
						source: function( request, response ) {
							$.ajax({
								url: "<?php echo $action_autocomplete' . $table_many . '; ?>",
								type: "POST",
								dataType: "json",
								data: {
									filter: {\'' . $relationship['primarykey_label'] . '\':request.term}
								},
								success: function( data ) {
									response( $.map( data, function( item ) {
										return {
											label: item.'. $relationship['primarykey_label'] . ',
											value: item.'. $relationship['primarykey_id'] . '
										};
									}));
								}
							});
						},
						select: function(event, ui) {
							$(this).parent().find(\'span\').remove();
							$(this).after($(\'<span>\').text(ui.item.label));
						}
					});';
			
					$autocomplete_view .= $function . "\n";
				}
			}
			
			$find = array(
				'{field_input}',
				'{field_hidden}',
				'{autocomplete_view}'
			);
			
			$replace = array(
				$field_input,
				$field_hidden,
				$autocomplete_view
			);
			
			$file_view_form = str_replace($find, $replace, $file_view_form);
				
			fwrite($view_form, $file_view_form);
			fclose($view_form);
		}
	}
	
	// The input of a column in the generated form, from its schema: a list
	// of the allowed values for ENUM, a text field limited to the length of
	// the column for the others (the values are checked again on writing).
	private function formInput(FieldSchema $column) {
		$name = $column->getName();
		$values = $column->getAllowedValues();

		if ($values !== null && stripos($column->getDbType(), 'enum') === 0) {
			$options = $column->isNullable() ? "\n\t\t\t\t\t\t\t\t\t\t<option value=\"\"></option>" : '';

			foreach ($values as $value) {
				$literal = var_export($value, true);

				$options .= "\n\t\t\t\t\t\t\t\t\t\t<option value=\"<?php echo esc($literal); ?>\"<?php echo (string) \$$name === $literal ? ' selected=\"selected\"' : ''; ?>><?php echo esc($literal); ?></option>";
			}

			return '<select name="' . $name . '" id="' . $name . '" class="form-control">' . $options . "\n\t\t\t\t\t\t\t\t\t</select>";
		}

		$maxlength = $column->isText() && $column->getLength() > 0 && $column->getLength() < 65535 ? ' maxlength="' . (int) $column->getLength() . '"' : '';

		return '<input type="text" name="' . $name . '" value="<?php echo esc($' . $name . '); ?>" placeholder="<?php echo $text_' . $name . '; ?>" id="' . $name . '" class="form-control"' . $maxlength . ' />';
	}

	private function createController($module, $table, $data) {
		$controller = fopen(DIR_MODULE . $module . '/controller/' . strtolower($table['NAME']) . '.php', 'w');
		
		$file_controller = file_get_contents(DIR_LIBRARY . 'generator/controller_file.dat');
		
		// Controller Part
		$text_fields = '';
		foreach ($data['fields'] as $field) {
			if (isset($field['check'])) {
				$text_fields .= '$this->data[\'text_' . $field['field'] . '\'] = $this->language->get(\'text_' . $field['field'] . '\');' . "\n";
			}
		}
		
		// Search Part
		$filters_query = '';
		$text_search = '';
		$action_search = '';
		$url_filters = '';
		$filters_data_filter = '';
		if (isset($data['search_check'])) {
			foreach ($data['fields'] as $field) {
				if (isset($field['field_search_check'])) {
					$filters_query .= 'if (isset($this->request->get[\'filter_' . $field['field'] . '\']) && is_string($this->request->get[\'filter_' . $field['field'] . '\'])) {
						$filter_' . $field['field'] . ' = $this->request->get[\'filter_' . $field['field'] . '\'];
					} else {
						$filter_' . $field['field'] . ' = null;
					}
					
					$this->data[\'filter_' . $field['field'] . '\'] = $filter_' . $field['field'] . ';';
					
					$url_filters .= 'if (isset($this->request->get[\'filter_' . $field['field'] . '\']) && is_string($this->request->get[\'filter_' . $field['field'] . '\'])) {
						$url .= \'&filter_' . $field['field'] . '=\' . urlencode(html_entity_decode($this->request->get[\'filter_' . $field['field'] . '\'], ENT_QUOTES, \'UTF-8\'));
					}';
					
					$filters_data_filter .= '\'filter_' . $field['field'] . '\' => $filter_' . $field['field'] . ',';
				}
			}
			
			$text_search .= '$this->data[\'button_filter\'] = $this->language->get(\'button_search\');';
			$text_search .= '$this->data[\'button_reset\'] = $this->language->get(\'button_reset\');';
			
			$action_search = '$this->data[\'action_search\'] = $this->url->link(\'' . $module . '/' . strtolower($table['NAME']) . '\', \'\', \'SSL\');';
		}
		
		// Pagination Part
		$page_query = '';
		$url_page = '';
		$limit = '';
		$filters_data_page = '';
		$pagination_controller = '';
		$url_pagination_filters = '';
		if (isset($data['pagination_check'])) {
			// page comes from the URL and ends up in the LIMIT and in the
			// pagination JavaScript: always an integer >= 1
			$page_query = 'if (isset($this->request->get[\'page\'])) {
				$page = max(1, (int) $this->request->get[\'page\']);
			} else {
				$page = 1;
			}';
				
			$url_page = 'if (isset($this->request->get[\'page\'])) {
				$url .= \'&page=\' . max(1, (int) $this->request->get[\'page\']);
			}';
				
			// written as it is into the generated source: only a number
			$limit = '$limit = ' . max(1, (int) $data['pagination_limit']) . ';';
				
			$filters_data_page = '\'start\' => ($page - 1) * $limit,
			\'limit\' => $limit';
				
			$pagination_controller = file_get_contents(DIR_LIBRARY . 'generator/controller_pagination.dat');
				
			$url_pagination_filters = '';
			foreach ($data['fields'] as $field) {
				if (isset($field['field_search_check'])) {
					$url_pagination_filters .= 'if (isset($this->request->get[\'filter_' . $field['field'] . '\']) && is_string($this->request->get[\'filter_' . $field['field'] . '\'])) {
						$url .= \'&filter_' . $field['field'] . '=\' . urlencode(html_entity_decode($this->request->get[\'filter_' . $field['field'] . '\'], ENT_QUOTES, \'UTF-8\'));
					}';
				}
			}
				
			$find = array(
				'{module}',
				'{Table}',
				'{table}',
				'{url_pagination_filters}'
			);
		
			$replace = array(
				$module,
				str_replace('_', '', ucfirst(strtolower($table['NAME']))),
				strtolower($table['NAME']),
				$url_pagination_filters
			);
		
			$pagination_controller = str_replace($find, $replace, $pagination_controller);
		}
		
		// Autocomplete Part
		$action_autocomplete = '';
		$autocomplete_controller = '';
		if (isset($data['relationship'])) {
		
			foreach ($data['relationship'] as $relationship) {
				$table_many = str_replace('_', '', ucfirst(strtolower($relationship['table_name'])));
					
				$action_autocomplete .= '$this->data[\'action_autocomplete' . $table_many . '\'] = $this->url->link(\'' . $module . '/' . strtolower($table['NAME']) . '/autocomplete' . $table_many . '\', \'\', \'SSL\');' . "\n";
			}
				
			// the rows of the related table whose label starts with what was
			// typed, read through the ORM: only the id and the label leave
			foreach ($data['relationship'] as $relationship) {
				$table_many = str_replace('_', '', ucfirst(strtolower($relationship['table_name'])));
				$related = var_export($relationship['table_name'], true);
				$id = var_export($relationship['primarykey_id'], true);
				$label = var_export($relationship['primarykey_label'], true);
		
				$function = 'public function autocomplete' . $table_many . '() {
					$result = array();
		
					if (isset($this->request->post[\'filter\'][' . $label . ']) && is_scalar($this->request->post[\'filter\'][' . $label . '])) {
						$term = addcslashes((string) $this->request->post[\'filter\'][' . $label . '], \'%_\\\\\') . \'%\';

						foreach ($this->orm->table(' . $related . ')->findBy(array(' . var_export($relationship['primarykey_label'] . ' LIKE', true) . ' => $term), ' . $label . ', 10) as $row) {
							$result[] = array(' . $id . ' => $row[' . $id . '], ' . $label . ' => $row[' . $label . ']);
						}
					}
		
					$this->response->setOutput(json_encode($result));
				}';
		
				$autocomplete_controller .= $function . "\n";
			}
		}
		
		// Insert/Update Part
		$text_update = '';
		$action_update = '';
		$insert_controller = '';
		if (isset($data['insert_check'])) {
			$text_update = '$this->data[\'button_edit\'] = $this->language->get(\'button_edit\');';
				
			$action_update = '$this->data[\'action_update\'] = $this->url->link(\'' . $module . '/' . strtolower($table['NAME']) . '/update\', $url, \'SSL\');';
			
			$insert_controller = file_get_contents(DIR_LIBRARY . 'generator/controller_insert.dat');
			
			$text_fields_insert = '';
			foreach ($data['fields'] as $field) {
				if (isset($field['field_insert_check'])) {
					$text_fields_insert .= '$this->data[\'text_' . $field['field'] . '\'] = $this->language->get(\'text_' . $field['field'] . '\');' . "\n";
				}
			}
			
			$test_key = '';
			$test_key_array = array();
			foreach ($data['fields'] as $field) {
				if (isset($field['key_check'])) {
					$test_key_array[] = '!empty($this->request->post[\'' . $field['field'] . '\'])';
				}
			}
			$test_key = implode(" && ", $test_key_array);
			
			$field_key_update = '';
			foreach ($data['fields'] as $field) {
				if (isset($field['key_check'])) {
					$field_key_update .= '$this->data[\'' . $field['field'] . '\'] = is_scalar($this->request->post[\'' . $field['field'] . '\']) ? $this->request->post[\'' . $field['field'] . '\'] : \'\';';
				}
			}
			
			$field_key_insert = '';
			foreach ($data['fields'] as $field) {
				if (isset($field['key_check'])) {
					$field_key_insert .= '$this->data[\'' . $field['field'] . '\'] = \'\';';
				}
			}
			
			$check_field_insert = '';
			foreach ($data['fields'] as $field) {
				if (isset($field['field_insert_check'])) {
					$check_field_insert .= 'if (isset($this->request->post[\'' . $field['field'] . '\']) && is_scalar($this->request->post[\'' . $field['field'] . '\'])) {
						$this->data[\'' . $field['field'] . '\'] = $this->request->post[\'' . $field['field'] . '\'];
					} elseif (isset($' . strtolower($table['NAME']) . ')) {
						$this->data[\'' . $field['field'] . '\'] = $' . strtolower($table['NAME']) . '[\'' . $field['field'] . '\'];
					} else {
						$this->data[\'' . $field['field'] . '\'] = \'\';
					}';
				}
			}
			
			$find = array(
				'{Module}',
				'{module}',
				'{Table}',
				'{table}',
				'{text_fields_insert}',
				'{action_autocomplete}',
				'{test_key}',
				'{field_key_update}',
				'{field_key_insert}',
				'{check_field_insert}',
				'{url_filters}',
				'{url_page}'
			);
			
			$replace = array(
				str_replace('_', '', ucfirst(strtolower($module))),
				$module,
				str_replace('_', '', ucfirst(strtolower($table['NAME']))),
				strtolower($table['NAME']),
				$text_fields_insert,
				$action_autocomplete,
				$test_key,
				$field_key_update,
				$field_key_insert,
				$check_field_insert,
				$url_filters,
				$url_page
			);
			
			$insert_controller = str_replace($find, $replace, $insert_controller);
		}
		
		// Delete Part
		$text_delete = '';
		$action_delete = '';
		$delete_controller = '';
		if (isset($data['delete_check'])) {
			$text_delete = '$this->data[\'button_delete\'] = $this->language->get(\'button_delete\');';
				
			$action_delete = '$this->data[\'action_delete\'] = $this->url->link(\'' . $module . '/' . strtolower($table['NAME']) . '/delete\', $url, \'SSL\');';
			
			$delete_controller = file_get_contents(DIR_LIBRARY . 'generator/controller_delete.dat');
			
			$test_key = '';
			$test_key_array = array();
			foreach ($data['fields'] as $field) {
				if (isset($field['key_check'])) {
					$test_key_array[] = '!isset($this->request->post[\'' . $field['field'] . '\'])';
				}
			}
			$test_key = implode(" || ", $test_key_array);
			
			$find = array(
				'{module}',
				'{Table}',
				'{table}',
				'{test_key}',
				'{url_filters}',
				'{url_page}'
			);
				
			$replace = array(
				$module,
				str_replace('_', '', ucfirst(strtolower($table['NAME']))),
				strtolower($table['NAME']),
				$test_key,
				$url_filters,
				$url_page
			);
				
			$delete_controller = str_replace($find, $replace, $delete_controller);
		}

		// List Part
		$list_controller = file_get_contents(DIR_LIBRARY . 'generator/controller_list.dat');
		
		$find = array(
			'{Module}',
			'{module}',
			'{Table}',
			'{table}',
			'{filters_query}',
			'{page_query}',
			'{url_filters}',
			'{url_page}',
			'{action_update}',
			'{action_delete}',
			'{action_search}',
			'{action_autocomplete}',
			'{limit}',
			'{filters_data_filter}',
			'{filters_data_page}',
			'{text_fields}',
			'{text_search}',
			'{text_update}',
			'{text_delete}',
			'{pagination_controller}'
		);
			
		$replace = array(
			str_replace('_', '', ucfirst(strtolower($module))),
			$module,
			str_replace('_', '', ucfirst(strtolower($table['NAME']))),
			strtolower($table['NAME']),
			$filters_query,
			$page_query,
			$url_filters,
			$url_page,
			$action_update,
			$action_delete,
			$action_search,
			$action_autocomplete,
			$limit,
			$filters_data_filter,
			$filters_data_page,
			$text_fields,
			$text_search,
			$text_update,
			$text_delete,
			$pagination_controller
		);
			
		$list_controller = str_replace($find, $replace, $list_controller);
		
		
		$find = array(
			'{Module}',
			'{module}',
			'{Table}',
			'{table}',
			'{list_controller}',
			'{insert_controller}',
			'{delete_controller}',
			'{autocomplete_controller}'
		);
		
		$replace = array(
			str_replace('_', '', ucfirst(strtolower($module))),
			$module,
			str_replace('_', '', ucfirst(strtolower($table['NAME']))),
			strtolower($table['NAME']),
			$list_controller,
			$insert_controller,
			$delete_controller,
			$autocomplete_controller,
			$pagination_controller,
			
			$filters_query,
			$filters_data_filter,
			$filters_data_page,
			
			$page_query,
			
			$url_filters,
			$url_page,
			$url_pagination_filters,
				
			$text_fields,
			$text_search,
			$text_update,
			$text_delete,
			$text_fields_insert,
			
			$action_delete,
			$action_search,
			$action_autocomplete,
			
			$test_key,
			$field_key_update,
			$field_key_insert,
			$check_field_insert,
			
			$limit
			
		);
		
		$file_controller = str_replace($find, $replace, $file_controller);
			
		fwrite($controller, $file_controller);
		fclose($controller);
	}
	
	// Texts of the module, one file per active language: labels (title,
	// list, fields: the same in every language until they are translated
	// from Admin > Languages) and menu items. The common messages (added,
	// updated, deleted) are in the user side's main language file.
	private function createLanguage($module, $table, $data) {
		$name = strtolower($table['NAME']);
		$Table = str_replace('_', '', ucfirst($name));

		$strings = array(
			'heading_title' => ucfirst(strtolower($module)),
			'text_list'     => ucfirst($name),
		);

		foreach ($data['fields'] as $field) {
			$strings['text_' . $field['field']] = ucfirst(strtolower($field['field']));
		}

		$defaultAdd = $this->textAdd($this->defaultLanguage());

		foreach ($this->languages() as $language) {
			if (!$language['status']) {
				continue;
			}

			$dir = DIR_MODULE . $module . '/language/' . $language['directory'] . '/';

			if (!is_dir($dir)) {
				mkdir($dir, 0775, true);
			}

			$this->writeStrings($dir . $name . '.php', $strings);

			// the menu translates the titles stored in the DB (see createInstall),
			// so the key is the title in the default language; there's one file
			// per module, collecting the items of all its tables
			$menu = $this->readStrings($dir . 'menu.php');
			$menu[$Table] = $Table;

			if (!empty($data['insert_check'])) {
				$menu[$defaultAdd . ' ' . $Table] = $this->textAdd($language) . ' ' . $Table;
			}

			$this->writeStrings($dir . 'menu.php', $menu);
		}
	}

	private function languages() {
		$db = UtilityDB::getDBfromTable('krs_languages');
		$stmt = $db->prepare('SELECT * FROM t:languages ORDER BY SORT_ORDER, NAME');
		$stmt->bindTable('languages', 'krs_languages');
		$stmt->execute();

		$languages = array();

		foreach ($stmt->fetchAll() as $row) {
			$languages[$row['CODE']] = array(
				'code'      => $row['CODE'],
				'status'    => $row['STATUS'],
				'directory' => $row['DIRECTORY'],
				'filename'  => $row['FILENAME'],
			);
		}

		return $languages;
	}

	private function defaultLanguage() {
		return Language::choose($this->languages(), array($this->config->get('setting.language')));
	}

	// "New" in the given language (text_add of the user side), for the menu
	// item of the insert form; if the language lacks it, the default's one
	private function textAdd($language) {
		foreach (array($language, $this->defaultLanguage()) as $candidate) {
			$strings = $this->readStrings(DIR_MODULE . 'standard/language/' . $candidate['directory'] . '/' . $candidate['filename'] . '.php');

			if (isset($strings['text_add'])) {
				return $strings['text_add'];
			}
		}

		return 'New';
	}

	private function readStrings($file) {
		if (!is_file($file)) {
			return array();
		}

		$_ = array();

		include $file;

		return $_;
	}

	// var_export: field names and texts go into the file as correctly escaped
	// PHP strings, whatever characters they contain
	private function writeStrings($file, $strings) {
		$php = "<?php\n";

		foreach ($strings as $key => $text) {
			$php .= '$_[' . var_export((string) $key, true) . '] = ' . var_export((string) $text, true) . ";\n";
		}

		file_put_contents($file, $php . "?>\n");
	}

}
?>