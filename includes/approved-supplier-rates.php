<?php
if (!defined('ABSPATH')) exit;

/** Append-only master rate revisions; existing PO line prices are never updated. */
trait BSM_Approved_Supplier_Rates {
    private function supplier_rate_rows($date = null, $item_ids = []) {
        global $wpdb; $p=$this->prefix;
        $where=$date ? $wpdb->prepare('r.effective_date<=%s',$date) : '1=1';
        if($item_ids) $where.=' AND r.item_id IN ('.implode(',',array_map('intval',$item_ids)).')';
        $rows=$wpdb->get_results("SELECT r.*,i.item_name,i.status item_status,v.vendor_name,v.status vendor_status,u.unit_name,COALESCE(a.name,w.display_name) updated_by_name
          FROM {$p}approved_supplier_rates r LEFT JOIN {$p}items i ON i.id=r.item_id
          LEFT JOIN {$p}vendors v ON v.id=r.vendor_id LEFT JOIN {$p}units u ON u.id=r.unit_id
          LEFT JOIN {$wpdb->users} w ON w.ID=r.updated_by LEFT JOIN {$p}users a ON a.wp_user_id=r.updated_by
          WHERE $where AND NOT EXISTS (SELECT 1 FROM {$p}approved_supplier_rates n WHERE n.item_id=r.item_id AND n.vendor_id=r.vendor_id
            ".($date?$wpdb->prepare('AND n.effective_date<=%s',$date):'')."
            AND (n.effective_date>r.effective_date OR (n.effective_date=r.effective_date AND n.id>r.id)))
          ORDER BY i.item_name,v.vendor_name,r.id",ARRAY_A);
        if($rows===null) throw new Exception('Unable to load approved supplier rates.');
        return $rows;
    }
    private function supplier_rate_current($item,$vendor) {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->prefix}approved_supplier_rates WHERE item_id=%d AND vendor_id=%d ORDER BY effective_date DESC,id DESC LIMIT 1",$item,$vendor),ARRAY_A);
    }
    private function supplier_rate_master($value,$type) {
        global $wpdb;$p=$this->prefix;
        $value=trim((string)$value);$column=$type==='items'?'item_name':'vendor_name';
        if($value==='') throw new Exception('Select a '.($type==='items'?'material':'supplier').'.');
        $rows=$wpdb->get_results(ctype_digit($value)
          ?$wpdb->prepare("SELECT * FROM {$p}$type WHERE id=%d AND status='active'",(int)$value)
          :$wpdb->prepare("SELECT * FROM {$p}$type WHERE $column=%s AND status='active'",$value),ARRAY_A);
        if(count($rows??[])!==1) throw new Exception('Unknown or ambiguous '.($type==='items'?'material':'supplier').': '.$value.'. Use the master ID.');
        return $rows[0];
    }
    private function supplier_rate_validate($input) {
        global $wpdb;$p=$this->prefix;
        if(!is_array($input)) throw new Exception('Invalid rate row.');
        $item=$this->supplier_rate_master($input['item_id']??$input['material']??'','items');
        $vendor=$this->supplier_rate_master($input['vendor_id']??$input['supplier']??'','vendors');
        $unit=(int)$item['unit_id'];
        $unit_name=$wpdb->get_var($wpdb->prepare("SELECT unit_name FROM {$p}units WHERE id=%d",$unit));
        if(!$unit||!$unit_name) throw new Exception('Set a unit for this material in the Item Master first.');
        if(!empty($input['unit'])&&strcasecmp(trim((string)$input['unit']),(string)$unit_name)!==0) throw new Exception('Unit must match the Item Master ('.$unit_name.').');
        $rate=trim((string)($input['rate']??''));
        if(!preg_match('/^\d{1,14}(\.\d{1,2})?$/D',$rate)) throw new Exception('Enter a non-negative approved rate with up to two decimals.');
        $status=strtolower(trim((string)($input['status']??'active')));
        if(!in_array($status,['active','inactive'],true)) throw new Exception('Status must be Active or Inactive.');
        $date=current_time('Y-m-d');
        $old=$this->supplier_rate_current($item['id'],$vendor['id']);
        if($old && $date<$old['effective_date']) throw new Exception('Effective date cannot precede the latest revision ('.$old['effective_date'].').');
        $data=['item_id'=>(int)$item['id'],'vendor_id'=>(int)$vendor['id'],'unit_id'=>$unit,'rate'=>$rate,'effective_date'=>$date,'status'=>$status];
        return ['data'=>$data,'material'=>$item['item_name'],'supplier'=>$vendor['vendor_name'],'unit'=>$unit_name,'previous_rate'=>($old&&$old['status']!=='deleted'?$old['rate']:null),'expected_id'=>(int)($old&&$old['status']!=='deleted'?$old['id']:0),'action'=>$old&&$old['status']!=='deleted'?'Update':'Add'];
    }
    private function supplier_rate_append($data) {
        global $wpdb;
        $data['updated_by']=get_current_user_id();$data['updated_at']=current_time('mysql');
        if($wpdb->insert($this->prefix.'approved_supplier_rates',$data)===false) throw new Exception('Unable to save the approved rate.');
    }

    /** Save item details and rate revisions together, using the shared rate lock. */
    private function supplier_rate_save_item($id,$row,$changes) {
        global $wpdb;$table=$this->prefix.'items';
        $this->deny_employee_settings('items');
        $lock=$this->ops_lock('approved_supplier_rates');
        try {
            $this->sp_write($wpdb->query('START TRANSACTION'));
            if($id){
                if(!$wpdb->get_var($wpdb->prepare("SELECT id FROM $table WHERE id=%d FOR UPDATE",$id)))throw new Exception('Item not found.');
                $this->sp_write($wpdb->update($table,$row,['id'=>$id]));
            }else{
                $this->sp_write($wpdb->insert($table,$row));$id=(int)$wpdb->insert_id;
                if(!$id)throw new Exception('Unable to save item.');
            }
            $seen=[];
            foreach($changes as $input){
                if(!is_array($input))throw new Exception('Invalid supplier rate.');
                $vendor=(int)($input['vendor_id']??0);
                if(!$vendor||isset($seen[$vendor]))throw new Exception('Select each supplier only once.');
                $seen[$vendor]=true;
                if(!empty($input['delete'])){
                    if(!$this->nt_admin()&&($this->permission_matrix()===null||!$this->action_allowed('approved_supplier_rates','delete')))throw new Exception('You do not have permission to delete rates.');
                    $old=$this->supplier_rate_current($id,$vendor);
                    if(!$old||$old['status']==='deleted'||(int)$old['id']!==(int)($input['expected_id']??0))throw new Exception('Rate changed. Reopen the item and retry.');
                    $data=array_intersect_key($old,array_flip(['item_id','vendor_id','unit_id','rate']));
                    $data['effective_date']=current_time('Y-m-d');$data['status']='deleted';$this->supplier_rate_append($data);
                }else{
                    $input['item_id']=$id;$input['vendor_id']=$vendor;
                    $validated=$this->supplier_rate_validate($input);
                    if((int)($input['expected_id']??0)!==$validated['expected_id'])throw new Exception('Rate already exists or has changed. Reopen the item and retry.');
                    if(!$this->action_allowed('approved_supplier_rates',$validated['expected_id']?'edit':'add'))throw new Exception('You do not have permission to save this supplier rate.');
                    $this->supplier_rate_append($validated['data']);
                }
            }
            $this->sync_ledgers('items',$id);$this->sync_item_opening_stock($id);
            $this->sp_write($wpdb->query('COMMIT'));
            return $id;
        }catch(Throwable $e){$wpdb->query('ROLLBACK');throw $e;}
        finally{$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));}
    }

    public function ajax_approved_supplier_rates() {
        $this->verify_ajax();
        $op=sanitize_key($_POST['op']??'list');
        if($op==='history'&&!empty($_POST['item_master']))$this->deny_employee_settings('items');
        else $this->sp_access($op==='lookup'?['approved_supplier_rates','purchase_order_form','pending_po_items']:['approved_supplier_rates']);
        global $wpdb;$p=$this->prefix;
        try {
            if($op==='list') {
                $rows=array_values(array_filter($this->supplier_rate_rows(),fn($r)=>$r['status']!=='deleted'));
                wp_send_json_success(['rows'=>$rows,'admin'=>$this->nt_admin()]);
            }
            if($op==='lookup') {
                $date=$this->sp_date(wp_unslash($_POST['date']??current_time('Y-m-d')));
                $ids=array_values(array_unique(array_filter(array_map('intval',explode(',',sanitize_text_field($_POST['item_ids']??''))))));
                if(!$ids||count($ids)>1000) throw new Exception('Select valid materials.');
                $rows=array_values(array_filter($this->supplier_rate_rows($date,$ids),fn($r)=>$r['status']==='active'&&$r['vendor_status']==='active'&&$r['item_status']==='active'&&trim((string)$r['vendor_name'])!==''));
                wp_send_json_success(['rows'=>array_map(fn($r)=>array_intersect_key($r,array_flip(['item_id','vendor_id','unit_id','rate','effective_date'])),$rows)]);
            }
            if($op==='history') {
                $rows=$wpdb->get_results($wpdb->prepare("SELECT r.*,COALESCE(a.name,w.display_name) updated_by_name,u.unit_name FROM {$p}approved_supplier_rates r LEFT JOIN {$wpdb->users} w ON w.ID=r.updated_by LEFT JOIN {$p}users a ON a.wp_user_id=r.updated_by LEFT JOIN {$p}units u ON u.id=r.unit_id WHERE r.item_id=%d AND r.vendor_id=%d AND r.id>COALESCE((SELECT MAX(d.id) FROM {$p}approved_supplier_rates d WHERE d.item_id=r.item_id AND d.vendor_id=r.vendor_id AND d.status='deleted'),0) ORDER BY r.effective_date DESC,r.id DESC",(int)($_POST['item_id']??0),(int)($_POST['vendor_id']??0)),ARRAY_A);
                if($rows===null)throw new Exception('Unable to load rate history.');
                $repairs=[];
                foreach($rows as $revision){
                    if(empty($revision['relinked_from_id']))continue;
                    $source=$wpdb->get_row($wpdb->prepare("SELECT id,item_id,vendor_id FROM {$p}approved_supplier_rates WHERE id=%d AND item_id=%d",(int)$revision['relinked_from_id'],(int)$revision['item_id']),ARRAY_A);
                    if(!$source)continue;
                    $prior=$wpdb->get_results($wpdb->prepare("SELECT r.*,u.unit_name,COALESCE(a.name,w.display_name) updated_by_name FROM {$p}approved_supplier_rates r LEFT JOIN {$p}units u ON u.id=r.unit_id LEFT JOIN {$wpdb->users} w ON w.ID=r.updated_by LEFT JOIN {$p}users a ON a.wp_user_id=r.updated_by WHERE r.item_id=%d AND r.vendor_id=%d AND r.id<=%d AND r.id>COALESCE((SELECT MAX(d.id) FROM {$p}approved_supplier_rates d WHERE d.item_id=r.item_id AND d.vendor_id=r.vendor_id AND d.status='deleted' AND d.id<%d),0) ORDER BY r.effective_date DESC,r.id DESC",(int)$source['item_id'],(int)$source['vendor_id'],(int)$source['id'],(int)$source['id']),ARRAY_A);
                    if($prior===null)throw new Exception('Unable to load original supplier rate history.');
                    $repairs[]=['vendor_id'=>(int)$source['vendor_id'],'rows'=>$prior,'repaired_at'=>$revision['updated_at']];
                }
                wp_send_json_success(['rows'=>$rows,'repairs'=>$repairs]);
            }
            if(!in_array($op,['save','delete','preview','import','repair'],true)) throw new Exception('Invalid operation.');
            if(($op==='repair'||($op==='delete'&&($this->permission_matrix()===null||!$this->action_allowed('approved_supplier_rates','delete'))))&&!$this->nt_admin()) wp_send_json_error(['message'=>'Only administrators can delete rates or repair supplier links.'],403);
            $raw=wp_unslash($_POST['rows']??'[]');
            if(!is_string($raw)||strlen($raw)>500000) throw new Exception('Invalid or oversized upload.');
            $inputs=json_decode($raw,true);
            if($op!=='delete'&&(!is_array($inputs)||!$inputs||count($inputs)>1000)) throw new Exception('Enter 1 to 1000 rows.');
            $lock=$op==='preview'?null:$this->ops_lock('approved_supplier_rates');
            try {
                if($lock)$this->sp_write($wpdb->query('START TRANSACTION'));
                if($op==='repair'){
                    if(count($inputs)!==1||!is_array($inputs[0]))throw new Exception('Repair one approved rate at a time.');
                    $input=$inputs[0];$item=(int)($input['item_id']??0);$old_vendor=(int)($_POST['old_vendor_id']??0);
                    $new_vendor=(int)($input['vendor_id']??0);
                    if(!$item||!$old_vendor||!$new_vendor||$new_vendor===$old_vendor)throw new Exception('Select a different active supplier.');
                    $old=$this->supplier_rate_current($item,$old_vendor);
                    if(!$old||$old['status']==='deleted'||(int)$old['id']!==(int)($input['expected_id']??0))throw new Exception('Rate changed. Refresh and retry.');
                    $original=$wpdb->get_row($wpdb->prepare("SELECT id,vendor_name FROM {$p}vendors WHERE id=%d",$old_vendor),ARRAY_A);
                    if($wpdb->last_error)throw new Exception('Unable to verify the original supplier.');
                    if($original&&trim((string)$original['vendor_name'])!=='')throw new Exception('The original supplier exists. Only missing supplier links can be repaired.');
                    $validated=$this->supplier_rate_validate($input);
                    if($validated['expected_id']!==0)throw new Exception('An approved rate already exists for this material and supplier. Select another supplier or revise that rate separately.');
                    $retired=array_intersect_key($old,array_flip(['item_id','vendor_id','unit_id','rate']));
                    $retired['effective_date']=current_time('Y-m-d');$retired['status']='deleted';
                    $this->supplier_rate_append($retired);
                    $replacement=$validated['data'];$replacement['relinked_from_id']=(int)$old['id'];
                    $this->supplier_rate_append($replacement);
                    $this->sp_write($wpdb->query('COMMIT'));
                    $result=['message'=>'Supplier link repaired successfully. Original rate history retained.'];
                }elseif($op==='delete'){
                    $old=$this->supplier_rate_current((int)($_POST['item_id']??0),(int)($_POST['vendor_id']??0));
                    if(!$old||$old['status']==='deleted'||(int)$old['id']!==(int)($_POST['expected_id']??0)) throw new Exception('Rate changed. Refresh and retry.');
                    $data=array_intersect_key($old,array_flip(['item_id','vendor_id','unit_id','rate']));
                    $data['effective_date']=current_time('Y-m-d');$data['status']='deleted';$this->supplier_rate_append($data);
                    $this->sp_write($wpdb->query('COMMIT'));
                    $result=['message'=>'Approved rate deleted. Re-adding will start fresh history.'];
                } else {
                    $preview=[];$seen=[];$errors=0;
                    foreach($inputs as $i=>$input){
                        try{
                            $row=$this->supplier_rate_validate($input);$d=$row['data'];$key=$d['item_id'].':'.$d['vendor_id'];
                            if(isset($seen[$key])) throw new Exception('Duplicate material / supplier pair in this upload.');
                            $seen[$key]=true;
                            if($op==='save' || $op==='import') {
                                if((int)($input['expected_id']??0)!==$row['expected_id']) throw new Exception('Rate already exists or has changed. Refresh / preview again before saving.');
                            }
                            $preview[]=$row+['row'=>$i+2,'error'=>''];
                        } catch(Throwable $e) {$errors++;$preview[]=['row'=>$i+2,'error'=>$e->getMessage()];}
                    }
                    if($op==='preview') $result=['rows'=>$preview,'errors'=>$errors];
                    else{
                        if($errors) {foreach($preview as $row) if(!empty($row['error'])) throw new Exception('Row '.$row['row'].': '.$row['error']);}
                        if($op==='save'){
                            $mode=sanitize_key($_POST['entry_mode']??'material');
                            if(!in_array($mode,['material','supplier'],true)) throw new Exception('Invalid entry mode.');
                            $parent_key=$mode==='supplier'?'vendor_id':'item_id';
                            if(count(array_unique(array_map(static fn($row)=>(int)$row['data'][$parent_key],$preview)))!==1) throw new Exception('Select one '.$mode.' per form.');
                        }
                        foreach($preview as $row){if(!$this->action_allowed('approved_supplier_rates',$row['expected_id']?'edit':'add'))throw new Exception('You do not have permission to save this rate.');$this->supplier_rate_append($row['data']);}
                        $this->sp_write($wpdb->query('COMMIT'));$result=['message'=>count($preview).' approved rate(s) saved.'];
                    }
                }
            } catch(Throwable $e){if($lock)$wpdb->query('ROLLBACK');throw $e;}
            finally{if($lock)$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));}
            wp_send_json_success($result);
        } catch(Throwable $e){wp_send_json_error(['message'=>$e->getMessage()]);}
    }
}
